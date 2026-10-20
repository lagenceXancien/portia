<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A SharePoint binding can import only the files placed directly in its
 * folder, so that a tree of work folders can mirror a tree of SharePoint
 * folders without importing the same file twice. Existing bindings keep
 * importing their whole subtree.
 */
final class Version46770 extends AbstractMigration
{
    public function getDescription(): string { return 'SharePoint bindings can leave out subfolders.'; }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_binding') || $schema->getTable('sharepoint_binding')->hasColumn('include_subfolders')) {
            return;
        }

        $this->addSql('ALTER TABLE sharepoint_binding ADD include_subfolders TINYINT(1) DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('sharepoint_binding') && $schema->getTable('sharepoint_binding')->hasColumn('include_subfolders')) {
            $this->addSql('ALTER TABLE sharepoint_binding DROP include_subfolders');
        }
    }
}
