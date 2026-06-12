<?php

declare(strict_types=1);

namespace PlayLater\Console;

use PlayLater\Ingest\LegacySerializedData;
use PlayLater\Ingest\ReleaseIngestor;
use PlayLater\Support\Healthchecks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:migrate:legacy',
    description: 'Migrate rows from the legacy albums table into the new schema (idempotent).',
)]
final class MigrateLegacyCommand extends LockedCommand
{
    private const VALID_TYPES = ['album', 'single', 'compilation'];

    /**
     * @param array<string, mixed> $settings
     */
    public function __construct(
        private readonly \PDO $pdo,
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
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Legacy source table name', 'albums_legacy')
            ->addOption('chunk', null, InputOption::VALUE_REQUIRED, 'Rows per chunk', '1000');
    }

    protected function doExecute(InputInterface $input, OutputInterface $output, LoggerInterface $logger): array
    {
        $source = (string) $input->getOption('source');
        if (preg_match('/^[A-Za-z0-9_]+$/', $source) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid source table name "%s".', $source));
        }

        $chunkSize = max(1, (int) $input->getOption('chunk'));
        $stats = ['rows' => 0, 'clean' => 0, 'salvaged' => 0, 'flagged' => 0];
        $lastId = '';

        while (true) {
            $select = $this->pdo->prepare(
                "SELECT id, name, release_date, popularity, tracks, image, artists, genres, type
                 FROM `{$source}`
                 WHERE id > :last_id
                 ORDER BY id
                 LIMIT :chunk",
            );
            $select->bindValue('last_id', $lastId);
            $select->bindValue('chunk', $chunkSize, \PDO::PARAM_INT);
            $select->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $select->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }

            $this->pdo->beginTransaction();

            try {
                foreach ($rows as $row) {
                    $lastId = (string) $row['id'];
                    if ($lastId === '') {
                        continue;
                    }

                    $this->migrateRow($row, $stats);
                    $stats['rows']++;
                }

                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();

                throw $e;
            }

            $output->writeln(sprintf(
                'Migrated %d rows (clean: %d, salvaged: %d, flagged: %d) — last id %s',
                $stats['rows'],
                $stats['clean'],
                $stats['salvaged'],
                $stats['flagged'],
                $lastId,
            ));
        }

        return $stats;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int> $stats
     */
    private function migrateRow(array $row, array &$stats): void
    {
        $name = (string) $row['name'];

        $artistsBlob = isset($row['artists']) && \is_string($row['artists']) ? $row['artists'] : null;
        $parsed = LegacySerializedData::artists($artistsBlob);
        $artists = $parsed['artists'];

        if ($artistsBlob !== null && trim($artistsBlob) !== '') {
            $parsed['complete'] ? $stats['clean']++ : $stats['salvaged']++;
        }

        $needsEnrichment = !$parsed['complete'] || $artists === [];
        if ($needsEnrichment) {
            $stats['flagged']++;
        }

        $genres = LegacySerializedData::genres(
            isset($row['genres']) && \is_string($row['genres']) ? $row['genres'] : null,
        );

        $releaseDate = $this->normalizeDate($row['release_date'] ?? null);

        $type = isset($row['type']) && \is_string($row['type']) && \in_array($row['type'], self::VALID_TYPES, true)
            ? $row['type']
            : null;

        $popularity = isset($row['popularity']) && is_numeric($row['popularity'])
            ? min(100, max(0, (int) $row['popularity']))
            : null;

        $trackCount = isset($row['tracks']) && is_numeric($row['tracks']) ? (int) $row['tracks'] : null;

        $image = isset($row['image']) && \is_string($row['image']) && $row['image'] !== '' ? $row['image'] : null;

        $primaryArtist = $artists[0]['name'] ?? '';

        $insert = $this->pdo->prepare(
            "INSERT INTO albums (
                spotify_id, name, album_type, release_date, release_date_precision,
                track_count, popularity, image_url, image_source, artists, genres,
                source_providers, dedup_hash, needs_enrichment, created_at, updated_at
            ) VALUES (
                :spotify_id, :name, :album_type, :release_date, 'day',
                :track_count, :popularity, :image_url, :image_source, :artists, :genres,
                'legacy', :dedup_hash, :needs_enrichment, NOW(), NOW()
            )
            ON DUPLICATE KEY UPDATE
                name = COALESCE(name, VALUES(name)),
                album_type = COALESCE(album_type, VALUES(album_type)),
                release_date = COALESCE(release_date, VALUES(release_date)),
                track_count = COALESCE(track_count, VALUES(track_count)),
                popularity = COALESCE(popularity, VALUES(popularity)),
                image_url = COALESCE(image_url, VALUES(image_url)),
                image_source = COALESCE(image_source, VALUES(image_source)),
                artists = COALESCE(artists, VALUES(artists)),
                genres = COALESCE(genres, VALUES(genres)),
                source_providers = CONCAT_WS(',', NULLIF(source_providers, ''), 'legacy'),
                updated_at = NOW()",
        );

        $insert->execute([
            'spotify_id' => (string) $row['id'],
            'name' => $name,
            'album_type' => $type,
            'release_date' => $releaseDate,
            'track_count' => $trackCount,
            'popularity' => $popularity,
            'image_url' => $image,
            'image_source' => $image !== null ? 'spotify' : null,
            'artists' => $artists !== [] ? json_encode($artists, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE) : null,
            'genres' => $genres !== [] ? json_encode($genres, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE) : null,
            'dedup_hash' => ReleaseIngestor::dedupHash($primaryArtist, $name),
            'needs_enrichment' => $needsEnrichment ? 1 : 0,
        ]);
    }

    private function normalizeDate(mixed $raw): ?string
    {
        if (!\is_string($raw) || $raw === '' || str_starts_with($raw, '0000')) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($raw, 0, 10));

        return $date === false ? null : $date->format('Y-m-d');
    }
}
