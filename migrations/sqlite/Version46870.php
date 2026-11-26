<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The access an invitation promises (« Projets », 18/11): a project or a folder, granted once the person joins. */
final class Version46870 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Access promised by a workspace invitation.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('workspace_invitation') && !$schema->getTable('workspace_invitation')->hasColumn('promised_access')) {
            $this->addSql('ALTER TABLE workspace_invitation ADD COLUMN promised_access CLOB DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
