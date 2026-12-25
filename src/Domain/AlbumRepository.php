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
        $trackClause = $restrictTracks
            ? ' AND (track_count IS NULL OR track_count BETWEEN 4 AND 24)'
            : '';

        $sql = 'SELECT ' . self::COLUMNS . '
            FROM albums
            WHERE album_type = \'album\'
              AND release_date BETWEEN :from AND :to'
            . $trackClause . '
            ORDER BY popularity DESC, release_date DESC
            LIMIT :offset, :limit';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':from', $from->format('Y-m-d'));
        $stmt->bindValue(':to', $to->format('Y-m-d'));
        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $this->hydrateAll($stmt);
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
        $sql = 'SELECT ' . self::COLUMNS . ' FROM albums';

        if ($from !== null && $to !== null) {
            $sql .= ' WHERE release_date BETWEEN :from AND :to';
        }

        $sql .= ' ORDER BY popularity DESC LIMIT :offset, :limit';

        $stmt = $this->pdo->prepare($sql);

        if ($from !== null && $to !== null) {
            $stmt->bindValue(':from', $from->format('Y-m-d'));
            $stmt->bindValue(':to', $to->format('Y-m-d'));
        }

        $stmt->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $this->hydrateAll($stmt);
    }

    public function findBySpotifyId(string $id): ?Album
    {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM albums WHERE spotify_id = :spotify_id LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':spotify_id', $id);
        $stmt->execute();

        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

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
        $through = FridayWindow::fridayOnOrBefore($today);
        $cacheKey = $through->format('Y-m-d');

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
ORDER BY week_start DESC
SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':epoch', FridayWindow::ARCHIVE_EPOCH);
        $stmt->bindValue(':through', $through->format('Y-m-d'));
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
        );
    }
}
