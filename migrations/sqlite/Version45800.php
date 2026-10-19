<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Classifies personal and shared workspaces without deleting existing knowledge data.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('workspace')->hasColumn('kind')) {
            $this->addSql("ALTER TABLE workspace ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT 'shared'");
            $this->addSql('ALTER TABLE workspace ADD COLUMN kind_review_required BOOLEAN NOT NULL DEFAULT 0');
        }

        $this->addSql(<<<'SQL'
UPDATE workspace
SET kind = 'personal'
WHERE name = 'Personal' COLLATE BINARY
  AND NOT EXISTS (SELECT 1 FROM workspace_user wu WHERE wu.workspace_id = workspace.id)
  AND NOT EXISTS (SELECT 1 FROM workspace_invitation wi WHERE wi.workspace_id = workspace.id)
SQL);

        $this->addSql(<<<'SQL'
UPDATE workspace
SET kind_review_required = 1
WHERE (name = 'Personal' COLLATE BINARY AND kind = 'shared')
   OR (kind = 'personal' AND (
        EXISTS (SELECT 1 FROM microsoft_tenant_connection mtc WHERE mtc.workspace_id = workspace.id)
        OR EXISTS (SELECT 1 FROM rag_workspace_connection rwc WHERE rwc.workspace_id = workspace.id)
        OR EXISTS (SELECT 1 FROM sharepoint_source_scope sps WHERE sps.workspace_id = workspace.id)
   ))
SQL);
    }

    public function down(Schema $schema): void
    {
        if ($schema->getTable('workspace')->hasColumn('kind')) {
            $this->addSql('ALTER TABLE workspace DROP COLUMN kind');
            $this->addSql('ALTER TABLE workspace DROP COLUMN kind_review_required');
        }
    }
}
