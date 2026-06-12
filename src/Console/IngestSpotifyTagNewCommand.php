<?php

declare(strict_types=1);

namespace PlayLater\Console;

use PlayLater\Domain\FridayWindow;
use PlayLater\Ingest\ReleaseIngestor;
use PlayLater\Ingest\SpotifyTagNewProvider;
use PlayLater\Support\Healthchecks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(
    name: 'app:ingest:spotify-tag-new',
    description: 'Ingest new releases from the Spotify tag:new search feed.',
)]
final class IngestSpotifyTagNewCommand extends LockedCommand
{
    private const SINCE_DAYS_BEFORE_FRIDAY = 21;

    /**
     * @param array<string, mixed> $settings
     */
    public function __construct(
        private readonly SpotifyTagNewProvider $provider,
        private readonly ReleaseIngestor $ingestor,
        LockFactory $lockFactory,
        Healthchecks $healthchecks,
        LoggerInterface $logger,
        array $settings,
    ) {
        parent::__construct($lockFactory, $healthchecks, $logger, $settings);
    }

    protected function healthchecksKey(): string
    {
        return 'ingest';
    }

    protected function doExecute(InputInterface $input, OutputInterface $output, LoggerInterface $logger): array
    {
        if (!$this->provider->isAvailable()) {
            throw new \RuntimeException('Spotify tag:new provider is unavailable; aborting ingest.');
        }

        $today = new \DateTimeImmutable('today', new \DateTimeZone('America/New_York'));
        $since = FridayWindow::fridayOnOrBefore($today)
            ->modify(sprintf('-%d days', self::SINCE_DAYS_BEFORE_FRIDAY));

        $logger->info('Starting tag:new ingest.', ['since' => $since->format('Y-m-d')]);

        return $this->ingestor->ingest($this->provider->fetchNewReleases($since));
    }
}
