<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Same column as the MySQL migration: a binding can leave out subfolders. */
final class Version46770 extends AbstractMigration
{
    public function getDescription(): string { return 'SharePoint bindings can leave out subfolders.'; }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_binding') || $schema->getTable('sharepoint_binding')->hasColumn('include_subfolders')) {
            return;
        }

        $this->addSql('ALTER TABLE sharepoint_binding ADD COLUMN include_subfolders BOOLEAN DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
    }
}
