<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class ArtistAudience extends AbstractMigration
{
    public function up(): void
    {
        $this->execute('ALTER TABLE friday_catalog ADD COLUMN artist_listeners BIGINT UNSIGNED NULL DEFAULT NULL, ALGORITHM=INSTANT');
    }
}
