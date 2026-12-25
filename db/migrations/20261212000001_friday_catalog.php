<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class FridayCatalog extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE friday_catalog (
                group_mbid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
                spotify_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                name VARCHAR(512) NOT NULL,
                artists JSON NOT NULL,
                album_type ENUM('album','ep') NOT NULL,
                release_date DATE NOT NULL,
                image_url VARCHAR(256) NULL,
                row_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                INDEX ix_friday_spotify (spotify_id),
                INDEX ix_friday_date (release_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }
}
