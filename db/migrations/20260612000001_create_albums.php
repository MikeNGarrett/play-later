<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateAlbums extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE IF NOT EXISTS albums (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                spotify_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_general_ci NULL DEFAULT NULL,
                release_mbid CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NULL DEFAULT NULL,
                name VARCHAR(512) NOT NULL,
                album_type ENUM('album','single','compilation') NULL DEFAULT NULL,
                release_date DATE NULL DEFAULT NULL,
                release_date_precision ENUM('day','month','year') NOT NULL DEFAULT 'day',
                track_count SMALLINT UNSIGNED NULL DEFAULT NULL,
                popularity TINYINT UNSIGNED NULL DEFAULT NULL,
                image_url VARCHAR(1024) NULL DEFAULT NULL,
                image_source ENUM('spotify','caa') NULL DEFAULT NULL,
                artists JSON NULL DEFAULT NULL,
                genres JSON NULL DEFAULT NULL,
                source_providers SET('spotify_tag_new','listenbrainz_fresh','legacy') NOT NULL DEFAULT 'legacy',
                dedup_hash BINARY(20) NOT NULL,
                needs_enrichment TINYINT(1) NOT NULL DEFAULT 0,
                enrichment_failures TINYINT UNSIGNED NOT NULL DEFAULT 0,
                enriched_at DATETIME NULL DEFAULT NULL,
                popularity_checked_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_albums_spotify_id (spotify_id),
                UNIQUE KEY uq_albums_release_mbid (release_mbid),
                KEY idx_albums_type_date_pop (album_type, release_date, popularity),
                KEY idx_albums_pop_date (popularity DESC, release_date),
                KEY idx_albums_date_pop_checked (release_date, popularity_checked_at),
                KEY idx_albums_needs_enrichment (needs_enrichment, release_date),
                KEY idx_albums_dedup (dedup_hash, release_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS albums');
    }
}
