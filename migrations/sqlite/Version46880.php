<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A folder reserved to certain people (« Projets », decision 5, 18/11): what is shared above it stops there; its own
 * people, and the owners above it, still see it.
 */
final class Version46880 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A work folder reserved to certain people.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('work_folder') && !$schema->getTable('work_folder')->hasColumn('restricted')) {
            $this->addSql('ALTER TABLE work_folder ADD COLUMN restricted BOOLEAN DEFAULT 0 NOT NULL');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
