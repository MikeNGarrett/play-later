<?php

declare(strict_types=1);

namespace PlayLater\Domain;

use PlayLater\Support\Json;

final class AlbumRepository
{
    private const string COLUMNS = 'spotify_id, name, album_type, release_date, track_count, popularity, image_url, artists, genres';

    /** @var array<string, list<\DateTimeImmutable>> */
    private array $releaseWeekCache = [];

    public function __construct(
        private readonly \PDO $pdo,
    ) {}

    /**
     * Albums of type "album" released in the given window, most popular first.
     *
     * The homepage restricts to 4–24 tracks (or unknown count) — legacy
     * home.php:285. The date archive does NOT (legacy date.php:155 filtered
     * only type='album'), so it passes $restrictTracks = false.
     *
     * @return list<Album>
     */
    public function findReleasedBetween(
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        int $offset = 0,
        int $limit = 100,
        bool $restrictTracks = true,
    ): array {
        return $this->listing($from, $to, $offset, $limit, true, $restrictTracks);
    }

    /**
     * Music-bin listing: the unfiltered superset — every release (albums,
     * singles, compilations), optionally constrained to a window, most
     * popular first. Legacy all.php:279 applied no type or track filter;
     * that's the whole point of the bin ("remove the filters").
     *
     * @return list<Album>
     */
    public function findAllAlbums(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $to,
        int $offset = 0,
        int $limit = 100,
    ): array {
        return $this->listing($from, $to, $offset, $limit, false, false);
    }

    // Keep both branches bounded before combining them. In particular the unfiltered
    // Music Bin must not materialize the entire historical archive for page one.
    /** @return list<Album> */
    private function listing(
        ?\DateTimeImmutable $from,
        ?\DateTimeImmutable $to,
        int $offset,
        int $limit,
        bool $albumOnly,
        bool $restrictTracks,
    ): array {
        $legacyWhere = ['NOT EXISTS (SELECT 1 FROM friday_catalog f WHERE f.spotify_id = BINARY a.spotify_id)'];
        $fridayWhere = ['1=1'];
        $params = [];
        if ($from !== null && $to !== null) {
            $legacyWhere[] = 'a.release_date BETWEEN ? AND ?';
            $fridayWhere[] = 'f.release_date BETWEEN ? AND ?';
            $params = [$from->format('Y-m-d'), $to->format('Y-m-d')];
        }
        if ($albumOnly) {
            $legacyWhere[] = "a.album_type = 'album'";
        }
        if ($restrictTracks) {
            $tracks = '(a.track_count IS NULL OR a.track_count BETWEEN 4 AND 24)';
            $legacyWhere[] = $tracks;
            $fridayWhere[] = $tracks;
        }

        $cap = $offset + $limit;
        // The archive's popularity index uses ascending dates for ties. In a
        // dated view prefer recent releases, then a stable key for pagination.
        $direction = $from === null ? 'ASC' : 'DESC';
        // Listener counts are an internal key, never an Album rating. Legacy
        // rows have NULL here and keep their stored Spotify ordering.
        $order = "artist_listeners DESC, popularity DESC, release_date $direction, legacy_id ASC, group_mbid ASC";
        $legacy = 'SELECT ' . self::COLUMNS . ', a.id AS legacy_id, NULL AS group_mbid, NULL AS artist_listeners FROM albums a WHERE '
            . implode(' AND ', $legacyWhere) . " ORDER BY a.popularity DESC, a.release_date $direction, a.id ASC LIMIT $cap";
        $friday = self::FRIDAY_SELECT . ' WHERE ' . implode(' AND ', $fridayWhere) . " ORDER BY $order LIMIT $cap";
        $stmt = $this->pdo->prepare("SELECT * FROM (($legacy) UNION ALL ($friday)) catalog ORDER BY $order LIMIT $offset, $limit");
        $stmt->execute([...$params, ...$params]);

        return $this->hydrateAll($stmt);
    }

    // Only enrich from an exact, case-sensitive Spotify album match. Friday's
    // date and group remain authoritative; an unresolved row gets no Spotify action.
    private const string FRIDAY_SELECT = <<<'SQL'
        SELECT f.spotify_id, f.name, f.album_type, f.release_date, a.track_count,
               a.popularity, CASE WHEN f.image_url LIKE 'https://coverartarchive.org/%' AND a.image_source = 'spotify'
                                  THEN COALESCE(a.image_url, f.image_url)
                                  ELSE COALESCE(f.image_url, a.image_url) END AS image_url,
               f.artists, a.genres, a.id AS legacy_id, f.group_mbid, f.artist_listeners
          FROM friday_catalog f LEFT JOIN albums a
            ON a.spotify_id = f.spotify_id COLLATE ascii_general_ci AND BINARY a.spotify_id = f.spotify_id
        SQL;

    public function findBySpotifyId(string $id): ?Album
    {
        $stmt = $this->pdo->prepare(self::FRIDAY_SELECT . ' WHERE f.spotify_id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM albums WHERE spotify_id = ? AND BINARY spotify_id = ? LIMIT 1');
            $stmt->execute([$id, $id]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        }

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * Release weeks that actually contain at least one archived album,
     * newest first, capped at the current Friday to avoid future-dated rows.
     *
     * @return list<\DateTimeImmutable>
     */
    public function findPopulatedReleaseWeeks(\DateTimeImmutable $today): array
    {
        $cacheKey = $today->format('Y-m-d');

        if (isset($this->releaseWeekCache[$cacheKey])) {
            return $this->releaseWeekCache[$cacheKey];
        }

        $sql = <<<'SQL'
SELECT DISTINCT DATE_SUB(
    release_date,
    INTERVAL ((DAYOFWEEK(release_date) + 1) % 7) DAY
) AS week_start
FROM albums
WHERE album_type = 'album'
  AND release_date IS NOT NULL
  AND release_date >= :epoch
  AND release_date <= :through
UNION DISTINCT
SELECT DATE_SUB(release_date, INTERVAL ((DAYOFWEEK(release_date) + 1) % 7) DAY) AS week_start
FROM friday_catalog WHERE release_date BETWEEN :friday_epoch AND :friday_through
ORDER BY week_start DESC
SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':epoch', FridayWindow::ARCHIVE_EPOCH);
        $stmt->bindValue(':through', $today->format('Y-m-d'));
        $stmt->bindValue(':friday_epoch', FridayWindow::ARCHIVE_EPOCH);
        $stmt->bindValue(':friday_through', $today->format('Y-m-d'));
        $stmt->execute();

        $weeks = [];

        while (($week = $stmt->fetchColumn()) !== false) {
            if (!\is_string($week) || $week === '') {
                continue;
            }

            $weeks[] = new \DateTimeImmutable($week, new \DateTimeZone(FridayWindow::TIMEZONE));
        }

        return $this->releaseWeekCache[$cacheKey] = $weeks;
    }

    /**
     * @return list<Album>
     */
    private function hydrateAll(\PDOStatement $stmt): array
    {
        $albums = [];
        while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $albums[] = $this->hydrate($row);
        }

        return $albums;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Album
    {
        $releaseDate = null;
        if (isset($row['release_date']) && is_string($row['release_date']) && $row['release_date'] !== '') {
            $releaseDate = new \DateTimeImmutable(
                $row['release_date'],
                new \DateTimeZone(FridayWindow::TIMEZONE),
            );
        }

        /** @var list<array{id: ?string, name: string}> $artists */
        $artists = Json::decodeList(isset($row['artists']) && is_string($row['artists']) ? $row['artists'] : null);

        /** @var list<string> $genres */
        $genres = Json::decodeList(isset($row['genres']) && is_string($row['genres']) ? $row['genres'] : null);

        return new Album(
            spotifyId: isset($row['spotify_id']) ? (string) $row['spotify_id'] : null,
            name: (string) $row['name'],
            albumType: isset($row['album_type']) ? (string) $row['album_type'] : null,
            releaseDate: $releaseDate,
            trackCount: isset($row['track_count']) ? (int) $row['track_count'] : null,
            popularity: isset($row['popularity']) ? (int) $row['popularity'] : null,
            imageUrl: isset($row['image_url']) ? (string) $row['image_url'] : null,
            artists: $artists,
            genres: $genres,
            groupMbid: $row['group_mbid'] ?? null,
        );
    }
}
