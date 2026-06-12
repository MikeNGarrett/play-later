<?php

declare(strict_types=1);

namespace PlayLater\Ingest;

interface NewReleaseProviderInterface
{
    /** Stable provider key stored in albums.source_providers, e.g. 'spotify_tag_new'. */
    public function name(): string;

    /** Cheap availability probe; result cached by the caller. False => skip provider, warn once. */
    public function isAvailable(): bool;

    /**
     * Yields releases discovered since $since. Implementations bound their own pagination.
     *
     * @return iterable<DiscoveredRelease>
     */
    public function fetchNewReleases(\DateTimeImmutable $since): iterable;
}
