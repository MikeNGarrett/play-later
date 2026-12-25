<?php

declare(strict_types=1);

namespace PlayLater\Ingest;

use Psr\Log\LoggerInterface;

/**
 * Persists DiscoveredRelease batches into the albums table with
 * cross-provider dedup (spotify_id -> release_mbid -> fuzzy hash+date).
 */
final class ReleaseIngestor
{
    private const CHUNK_SIZE = 50;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Normalized binary(20) dedup hash of primary artist + album name.
     */
    public static function dedupHash(string $primaryArtist, string $name): string
    {
        return sha1(self::normalize($primaryArtist) . '|' . self::normalize($name), true);
    }

    /**
     * @param iterable<DiscoveredRelease> $releases
     *
     * @return array<string, int>
     */
    public function ingest(iterable $releases): array
    {
        $stats = ['seen' => 0, 'inserted' => 0, 'merged' => 0, 'skipped' => 0];

        $chunk = [];
        foreach ($releases as $release) {
            $stats['seen']++;
            $chunk[] = $release;

            if (\count($chunk) >= self::CHUNK_SIZE) {
                $this->ingestChunk($chunk, $stats);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $this->ingestChunk($chunk, $stats);
        }

        return $stats;
    }

    /**
     * Transaction starts only once the chunk's data is fully in hand
     * (the source iterable performs network calls).
     *
     * @param list<DiscoveredRelease> $chunk
     * @param array<string, int> $stats
     */
    private function ingestChunk(array $chunk, array &$stats): void
    {
        $this->pdo->beginTransaction();

        try {
            foreach ($chunk as $release) {
                if (trim($release->name) === '') {
                    $stats['skipped']++;
                    continue;
                }

                $existing = $this->findExisting($release);
                if ($existing !== null) {
                    $this->merge((int) $existing['id'], (string) $existing['source_providers'], $release);
                    $stats['merged']++;
                } else {
                    $this->insert($release);
                    $stats['inserted']++;
                }
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            $this->logger->error('Ingest chunk failed; rolled back.', ['exception' => $e::class, 'code' => $e->getCode()]);

            throw $e;
        }
    }

    /**
     * @return array{id: int|string, source_providers: string}|null
     */
    private function findExisting(DiscoveredRelease $release): ?array
    {
        if ($release->spotifyId !== null) {
            $stmt = $this->pdo->prepare('SELECT id, source_providers FROM albums WHERE spotify_id = :sid LIMIT 1');
            $stmt->execute(['sid' => $release->spotifyId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (\is_array($row)) {
                return $row;
            }
        }

        if ($release->releaseMbid !== null) {
            $stmt = $this->pdo->prepare('SELECT id, source_providers FROM albums WHERE release_mbid = :mbid LIMIT 1');
            $stmt->execute(['mbid' => $release->releaseMbid]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (\is_array($row)) {
                return $row;
            }
        }

        if ($release->releaseDate !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT id, source_providers FROM albums
                 WHERE dedup_hash = :hash AND release_date BETWEEN :from AND :to
                 ORDER BY id LIMIT 1',
            );
            $stmt->execute([
                'hash' => $this->hashFor($release),
                'from' => $release->releaseDate->modify('-7 days')->format('Y-m-d'),
                'to' => $release->releaseDate->modify('+7 days')->format('Y-m-d'),
            ]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (\is_array($row)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Merge = fill only NULL columns, then union the provider into source_providers.
     */
    private function merge(int $id, string $currentProviders, DiscoveredRelease $release): void
    {
        $providers = array_values(array_filter(explode(',', $currentProviders), static fn(string $p): bool => $p !== ''));
        if (!\in_array($release->provider, $providers, true)) {
            $providers[] = $release->provider;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE albums SET
                spotify_id = COALESCE(spotify_id, :spotify_id),
                release_mbid = COALESCE(release_mbid, :release_mbid),
                album_type = COALESCE(album_type, :album_type),
                release_date = COALESCE(release_date, :release_date),
                track_count = COALESCE(track_count, :track_count),
                image_url = COALESCE(image_url, :image_url),
                image_source = COALESCE(image_source, :image_source),
                artists = COALESCE(artists, :artists),
                source_providers = :providers,
                updated_at = NOW()
             WHERE id = :id',
        );

        $stmt->execute([
            'spotify_id' => $release->spotifyId,
            'release_mbid' => $release->releaseMbid,
            'album_type' => $release->albumType,
            'release_date' => $release->releaseDate?->format('Y-m-d'),
            'track_count' => $release->trackCount,
            'image_url' => $release->imageUrl,
            'image_source' => $release->imageUrl !== null ? $release->imageSource : null,
            'artists' => $release->artists !== [] ? json_encode($release->artists, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE) : null,
            'providers' => implode(',', $providers),
            'id' => $id,
        ]);
    }

    private function insert(DiscoveredRelease $release): void
    {
        $needsEnrichment = $release->artists === []
            || $release->trackCount === null
            || $release->albumType === null
            || $release->imageUrl === null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO albums (
                spotify_id, release_mbid, name, album_type, release_date, release_date_precision,
                track_count, image_url, image_source, artists, source_providers,
                dedup_hash, needs_enrichment, created_at, updated_at
            ) VALUES (
                :spotify_id, :release_mbid, :name, :album_type, :release_date, :precision,
                :track_count, :image_url, :image_source, :artists, :providers,
                :dedup_hash, :needs_enrichment, NOW(), NOW()
            )',
        );

        $stmt->execute([
            'spotify_id' => $release->spotifyId,
            'release_mbid' => $release->releaseMbid,
            'name' => $release->name,
            'album_type' => $release->albumType,
            'release_date' => $release->releaseDate?->format('Y-m-d'),
            'precision' => $release->releaseDatePrecision,
            'track_count' => $release->trackCount,
            'image_url' => $release->imageUrl,
            'image_source' => $release->imageUrl !== null ? $release->imageSource : null,
            'artists' => $release->artists !== [] ? json_encode($release->artists, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE) : null,
            'providers' => $release->provider,
            'dedup_hash' => $this->hashFor($release),
            'needs_enrichment' => $needsEnrichment ? 1 : 0,
        ]);
    }

    private function hashFor(DiscoveredRelease $release): string
    {
        $primaryArtist = $release->artists[0]['name'] ?? '';

        return self::dedupHash($primaryArtist, $release->name);
    }

    private static function normalize(string $value): string
    {
        $value = mb_strtolower($value);

        $transliterated = transliterator_transliterate('Any-Latin; Latin-ASCII', $value);
        if (\is_string($transliterated)) {
            $value = $transliterated;
        }

        $value = (string) preg_replace('/\((deluxe|expanded|remaster|edition|bonus|anniversary)[^)]*\)/i', '', $value);
        $value = strtolower($value);

        return (string) preg_replace('/[^a-z0-9]+/', '', $value);
    }
}
