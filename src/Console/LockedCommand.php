<?php

declare(strict_types=1);

namespace PlayLater\Console;

use PlayLater\Support\Healthchecks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Base class for cron commands: single-flight lock, healthchecks.io pings
 * around execution, and a stats summary line on completion.
 */
abstract class LockedCommand extends Command
{
    private const LOCK_TTL_SECONDS = 3600.0;

    /**
     * @param array<string, mixed> $settings
     */
    public function __construct(
        private readonly LockFactory $lockFactory,
        private readonly Healthchecks $healthchecks,
        protected readonly LoggerInterface $logger,
        private readonly array $settings,
    ) {
        parent::__construct();
    }

    /**
     * Runs the actual job. Returns a flat stats array (string keys, scalar values).
     *
     * @return array<string, int|float|string>
     */
    abstract protected function doExecute(InputInterface $input, OutputInterface $output, LoggerInterface $logger): array;

    /**
     * Key into settings['healthchecks'] for this command's ping URL.
     * Empty string (or a missing/empty setting) disables pings.
     */
    protected function healthchecksKey(): string
    {
        return '';
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $this->getName();
        $lock = $this->lockFactory->createLock('command.' . $name, self::LOCK_TTL_SECONDS);

        if (!$lock->acquire()) {
            $this->logger->warning('Command is already running; skipping.', ['command' => $name]);
            $output->writeln(sprintf('<comment>%s is already running; skipping.</comment>', $name));

            return Command::FAILURE;
        }

        $pingUrl = $this->pingUrl();
        $this->healthchecks->start($pingUrl);
        $startedAt = microtime(true);

        try {
            $stats = $this->doExecute($input, $output, $this->logger);
            $stats['duration_s'] = round(microtime(true) - $startedAt, 2);
            $summary = $this->summarize($stats);

            $this->logger->info(sprintf('%s finished: %s', $name, $summary), $stats);
            $output->writeln(sprintf('%s finished: %s', $name, $summary));
            $this->healthchecks->success($pingUrl, $summary);

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->logger->error('Command failed.', [
                'command' => $name,
                'exception' => $e::class,
                'code' => $e->getCode(),
                'file' => basename($e->getFile()),
                'line' => $e->getLine(),
            ]);
            $output->writeln(sprintf('<error>%s failed.</error>', $name));
            $this->healthchecks->fail($pingUrl, $name . ' failed.');

            return Command::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function pingUrl(): string
    {
        $key = $this->healthchecksKey();
        if ($key === '') {
            return '';
        }

        $urls = $this->settings['healthchecks'] ?? [];

        return \is_array($urls) ? (string) ($urls[$key] ?? '') : '';
    }

    /**
     * @param array<string, int|float|string> $stats
     */
    private function summarize(array $stats): string
    {
        $parts = [];
        foreach ($stats as $key => $value) {
            $parts[] = $key . '=' . $value;
        }

        return $parts === [] ? 'no stats' : implode(' ', $parts);
    }
}
