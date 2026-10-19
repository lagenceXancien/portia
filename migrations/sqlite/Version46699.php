<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46699 extends AbstractMigration
{
    public function getDescription(): string { return 'Add a monthly credit budget to work folders (t29).'; }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) { return; }
        if ($schema->hasTable('work_folder') && !$schema->getTable('work_folder')->hasColumn('monthly_credit_budget')) {
            $this->addSql('ALTER TABLE work_folder ADD COLUMN monthly_credit_budget NUMERIC(23, 2) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) { return; }
        if ($schema->hasTable('work_folder') && $schema->getTable('work_folder')->hasColumn('monthly_credit_budget')) {
            $this->addSql('ALTER TABLE work_folder DROP COLUMN monthly_credit_budget');
        }
    }
}
