<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            $this->addSql(
                "ALTER TABLE workspace ADD kind VARCHAR(16) NOT NULL DEFAULT 'shared', "
                . 'ADD kind_review_required TINYINT(1) NOT NULL DEFAULT 0'
            );
        }

        $this->addSql(<<<'SQL'
UPDATE workspace w
SET w.kind = 'personal'
WHERE BINARY w.name = BINARY 'Personal'
  AND NOT EXISTS (SELECT 1 FROM workspace_user wu WHERE wu.workspace_id = w.id)
  AND NOT EXISTS (SELECT 1 FROM workspace_invitation wi WHERE wi.workspace_id = w.id)
SQL);

        $this->addSql(<<<'SQL'
UPDATE workspace w
SET w.kind_review_required = 1
WHERE (BINARY w.name = BINARY 'Personal' AND w.kind = 'shared')
   OR (w.kind = 'personal' AND (
        EXISTS (SELECT 1 FROM microsoft_tenant_connection mtc WHERE mtc.workspace_id = w.id)
        OR EXISTS (SELECT 1 FROM rag_workspace_connection rwc WHERE rwc.workspace_id = w.id)
        OR EXISTS (SELECT 1 FROM sharepoint_source_scope sps WHERE sps.workspace_id = w.id)
   ))
SQL);
    }

    public function down(Schema $schema): void
    {
        if ($schema->getTable('workspace')->hasColumn('kind')) {
            $this->addSql('ALTER TABLE workspace DROP kind, DROP kind_review_required');
        }
    }
}
