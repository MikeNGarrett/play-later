<?php

declare(strict_types=1);

namespace PlayLater\Console;

use PlayLater\Support\Healthchecks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:cache:prune',
    description: 'Prune expired filesystem cache entries and stale session files.',
)]
final class CachePruneCommand extends LockedCommand
{
    private const SESSION_MAX_AGE_DAYS = 14;

    /**
     * @param array<string, mixed> $appSettings
     */
    public function __construct(
        LockFactory $lockFactory,
        Healthchecks $healthchecks,
        LoggerInterface $logger,
        private readonly array $appSettings,
    ) {
        parent::__construct($lockFactory, $healthchecks, $logger, $appSettings);
    }

    protected function doExecute(InputInterface $input, OutputInterface $output, LoggerInterface $logger): array
    {
        $varDir = (string) $this->appSettings['var_dir'];
        $cacheDir = $varDir . '/cache';

        // Same namespaces + directory as the container's cache pool definitions.
        $pruned = 0;
        foreach (['spotify', 'app'] as $namespace) {
            $adapter = new FilesystemAdapter($namespace, 0, $cacheDir);
            if ($adapter->prune()) {
                $pruned++;
            }
        }

        $sessionsDeleted = $this->pruneSessions($varDir . '/sessions');

        return ['pools_pruned' => $pruned, 'sessions_deleted' => $sessionsDeleted];
    }

    private function pruneSessions(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $cutoff = time() - (self::SESSION_MAX_AGE_DAYS * 86400);
        $deleted = 0;

        $files = new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS);
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }

            if (!str_starts_with($file->getFilename(), 'sess_')) {
                continue;
            }

            if ($file->getMTime() < $cutoff && @unlink($file->getPathname())) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
