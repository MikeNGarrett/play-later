<?php

declare(strict_types=1);

namespace PlayLater\Console;

use PlayLater\Domain\FridayWindow;
use PlayLater\Spotify\SpotifyClient;
use PlayLater\Support\Healthchecks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:refresh:popularity',
    description: 'Refresh Spotify popularity scores for recent releases.',
)]
final class RefreshPopularityCommand extends LockedCommand
{
    private const WINDOW_DAYS_BEFORE_FRIDAY = 21;
    private const STALE_AFTER_HOURS = 20;
    private const MAX_ALBUMS = 5000;
    private const CHUNK_SIZE = 100;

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

    protected function healthchecksKey(): string
    {
        return 'popularity';
    }

    protected function doExecute(InputInterface $input, OutputInterface $output, LoggerInterface $logger): array
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('America/New_York'));
        $cutoff = FridayWindow::fridayOnOrBefore($today)
            ->modify(sprintf('-%d days', self::WINDOW_DAYS_BEFORE_FRIDAY));

        $stmt = $this->pdo->prepare(
            'SELECT spotify_id FROM albums
             WHERE spotify_id IS NOT NULL
               AND release_date >= :cutoff
               AND (popularity_checked_at IS NULL OR popularity_checked_at < NOW() - INTERVAL :stale_hours HOUR)
             LIMIT :max',
        );
        $stmt->bindValue('cutoff', $cutoff->format('Y-m-d'));
        $stmt->bindValue('stale_hours', self::STALE_AFTER_HOURS, \PDO::PARAM_INT);
        $stmt->bindValue('max', self::MAX_ALBUMS, \PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<string> $ids */
        $ids = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $stats = ['candidates' => \count($ids), 'updated' => 0, 'checked_only' => 0];

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            $albums = $this->spotify->getAlbumsBatch($chunk);

            $popularityById = [];
            foreach ($albums as $album) {
                if (!isset($album->id) || !\is_string($album->id)) {
                    continue;
                }
                $popularityById[$album->id] = isset($album->popularity) && is_numeric($album->popularity)
                    ? min(100, max(0, (int) $album->popularity))
                    : null;
            }

            $this->pdo->beginTransaction();

            try {
                foreach ($chunk as $id) {
                    $popularity = $popularityById[$id] ?? null;

                    if ($popularity !== null) {
                        $update = $this->pdo->prepare(
                            'UPDATE albums SET popularity = :popularity, popularity_checked_at = NOW(), updated_at = NOW()
                             WHERE spotify_id = :spotify_id',
                        );
                        $update->execute(['popularity' => $popularity, 'spotify_id' => $id]);
                        $stats['updated']++;
                    } else {
                        // Always stamp checked_at, even when popularity is missing,
                        // so absent albums do not clog the queue every run.
                        $update = $this->pdo->prepare(
                            'UPDATE albums SET popularity_checked_at = NOW(), updated_at = NOW()
                             WHERE spotify_id = :spotify_id',
                        );
                        $update->execute(['spotify_id' => $id]);
                        $stats['checked_only']++;
                    }
                }

                $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();

                throw $e;
            }
        }

        return $stats;
    }
}
