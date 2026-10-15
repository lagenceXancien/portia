<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44770 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stores the follow-up questions written alongside a watch run summary.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch_run') && !$schema->getTable('watch_run')->hasColumn('follow_ups')) {
            $this->addSql('ALTER TABLE watch_run ADD COLUMN follow_ups CLOB DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('watch_run') && $schema->getTable('watch_run')->hasColumn('follow_ups')) {
            $this->addSql('ALTER TABLE watch_run DROP COLUMN follow_ups');
        }
    }
}
