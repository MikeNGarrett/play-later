<?php

declare(strict_types=1);

namespace PlayLater\Console;

use PlayLater\Spotify\SpotifyClient;
use PlayLater\Support\Healthchecks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:enrich:albums',
    description: 'Fill in artists, track counts, art and metadata for albums flagged needs_enrichment.',
)]
final class EnrichAlbumsCommand extends LockedCommand
{
    private const CHUNK_SIZE = 100;
    private const MAX_FAILURES = 3;

    /**
     * @param array<string, mixed> $settings
     */
    public function __construct(
        private readonly \PDO $pdo,
        private readonly SpotifyClient $spotify,
        LockFactory $lockFactory,
        Healthchecks $healthchecks,
        LoggerInterface $logger,
        array $settings,
    ) {
        parent::__construct($lockFactory, $healthchecks, $logger, $settings);
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max albums to enrich this run', '500')
            ->addOption('backfill', null, InputOption::VALUE_NONE, 'Backfill mode: work oldest-first through the archive')
            ->addOption('budget', null, InputOption::VALUE_REQUIRED, 'Max albums to process in backfill mode', '3000');
    }

    protected function healthchecksKey(): string
    {
        return 'enrich';
    }

    protected function doExecute(InputInterface $input, OutputInterface $output, LoggerInterface $logger): array
    {
        $limit = max(1, (int) $input->getOption('limit'));
        $budget = max(1, (int) $input->getOption('budget'));
        $backfill = (bool) $input->getOption('backfill');
        $max = $backfill ? $budget : $limit;

        $order = $backfill ? 'ASC' : 'DESC';
        $stmt = $this->pdo->prepare(
            "SELECT spotify_id FROM albums
             WHERE needs_enrichment = 1
               AND enrichment_failures < :max_failures
               AND (album_type = 'album' OR album_type IS NULL)
               AND spotify_id IS NOT NULL
             ORDER BY release_date {$order}
             LIMIT :max",
        );
        $stmt->bindValue('max_failures', self::MAX_FAILURES, \PDO::PARAM_INT);
        $stmt->bindValue('max', $max, \PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<string> $ids */
        $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $stats = ['candidates' => \count($ids), 'enriched' => 0, 'missing' => 0];

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $albums = $this->spotify->getAlbumsBatch($chunk);

            $byId = [];
            foreach ($albums as $album) {
                if (isset($album->id) && \is_string($album->id)) {
                    $byId[$album->id] = $album;
                }
            }

            $this->pdo->beginTransaction();

            try {
                foreach ($chunk as $id) {
                    if (isset($byId[$id])) {
                        $this->applyEnrichment($id, $byId[$id]);
                        $stats['enriched']++;
                    } else {
                        $this->markFailure($id);
                        $stats['missing']++;
                    }
                }

                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();

                throw $e;
            }

            $output->writeln(sprintf(
                'Enriched %d / %d (missing: %d)',
                $stats['enriched'],
                $stats['candidates'],
                $stats['missing'],
            ));
        }

        return $stats;
    }

    private function applyEnrichment(string $spotifyId, object $album): void
    {
        $artists = [];
        foreach (\array_slice(\is_array($album->artists ?? null) ? $album->artists : [], 0, 5) as $artist) {
            if (!\is_object($artist) || !isset($artist->name) || !\is_string($artist->name)) {
                continue;
            }
            $artists[] = [
                'id' => isset($artist->id) && \is_string($artist->id) ? $artist->id : null,
                'name' => $artist->name,
            ];
        }

        $trackCount = null;
        if (isset($album->total_tracks) && is_numeric($album->total_tracks)) {
            $trackCount = (int) $album->total_tracks;
        } elseif (isset($album->tracks->total) && is_numeric($album->tracks->total)) {
            $trackCount = (int) $album->tracks->total;
        }

        $imageUrl = isset($album->images[0]->url) && \is_string($album->images[0]->url)
            ? $album->images[0]->url
            : null;

        $albumType = isset($album->album_type) && \is_string($album->album_type)
            && \in_array($album->album_type, ['album', 'single', 'compilation'], true)
            ? $album->album_type
            : null;

        $releaseDate = null;
        if (
            isset($album->release_date_precision, $album->release_date)
            && $album->release_date_precision === 'day'
            && \is_string($album->release_date)
        ) {
            $releaseDate = $album->release_date;
        }

        $popularity = isset($album->popularity) && is_numeric($album->popularity)
            ? min(100, max(0, (int) $album->popularity))
            : null;

        $stmt = $this->pdo->prepare(
            'UPDATE albums SET
                artists = COALESCE(:artists, artists),
                track_count = COALESCE(:track_count, track_count),
                image_url = COALESCE(:image_url, image_url),
                image_source = COALESCE(:image_source, image_source),
                album_type = COALESCE(:album_type, album_type),
                release_date = COALESCE(:release_date, release_date),
                popularity = COALESCE(:popularity, popularity),
                enriched_at = NOW(),
                needs_enrichment = 0,
                updated_at = NOW()
             WHERE spotify_id = :spotify_id',
        );

        $stmt->execute([
            'artists' => $artists !== [] ? json_encode($artists, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE) : null,
            'track_count' => $trackCount,
            'image_url' => $imageUrl,
            'image_source' => $imageUrl !== null ? 'spotify' : null,
            'album_type' => $albumType,
            'release_date' => $releaseDate,
            'popularity' => $popularity,
            'spotify_id' => $spotifyId,
        ]);
    }

    private function markFailure(string $spotifyId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE albums SET enrichment_failures = enrichment_failures + 1, updated_at = NOW()
             WHERE spotify_id = :spotify_id',
        );
        $stmt->execute(['spotify_id' => $spotifyId]);
    }
}
