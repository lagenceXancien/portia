<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fence managed RAG document state against superseded asynchronous operations.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('rag_remote_document')->hasColumn('active_operation_id')) {
            $this->addSql('ALTER TABLE rag_remote_document ADD active_operation_id VARCHAR(128) DEFAULT NULL');
        }
        // Preserve in-flight work on upgrades. Stale sources remain fenced.
        $this->addSql("UPDATE rag_remote_document SET active_operation_id = (SELECT o.idempotency_key FROM rag_remote_operation o WHERE o.document_id = rag_remote_document.id AND o.workspace_id = rag_remote_document.workspace_id AND o.assistant_id = rag_remote_document.assistant_id ORDER BY o.created_at DESC, o.id DESC LIMIT 1) WHERE status <> 'stale' AND active_operation_id IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rag_remote_document DROP COLUMN active_operation_id');
    }
}
