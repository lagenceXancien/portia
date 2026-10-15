<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds workspace-scoped managed RAG connections, assistants, documents, operations and usage.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('rag_workspace_connection')) {
            $this->addSql("CREATE TABLE rag_workspace_connection (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, provider VARCHAR(24) NOT NULL, region VARCHAR(8) NOT NULL, status VARCHAR(16) NOT NULL, enabled BOOLEAN NOT NULL, feature_flags CLOB NOT NULL, circuit_state VARCHAR(16) NOT NULL, circuit_failures INTEGER NOT NULL, circuit_opened_at DATETIME DEFAULT NULL, error_code VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_RAG_CONNECTION_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_RAG_CONNECTION_PROVIDER ON rag_workspace_connection(workspace_id,provider)');
        }
        if (!$schema->hasTable('rag_assistant_binding')) {
            $this->addSql("CREATE TABLE rag_assistant_binding (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, connection_id BLOB NOT NULL, assistant_name VARCHAR(63) NOT NULL, data_host VARCHAR(255) NOT NULL, region VARCHAR(8) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, synced_at DATETIME DEFAULT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_RAG_ASSISTANT_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_ASSISTANT_CONNECTION FOREIGN KEY(connection_id) REFERENCES rag_workspace_connection(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_RAG_ASSISTANT_WORKSPACE ON rag_assistant_binding(workspace_id)');
            $this->addSql('CREATE UNIQUE INDEX UNIQ_RAG_ASSISTANT_REMOTE ON rag_assistant_binding(assistant_name)');
            $this->addSql('CREATE INDEX IDX_RAG_ASSISTANT_CONNECTION ON rag_assistant_binding(connection_id)');
        }
        if (!$schema->hasTable('rag_remote_document')) {
            $this->addSql("CREATE TABLE rag_remote_document (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, assistant_id BLOB NOT NULL, binding_id BLOB NOT NULL, provenance_id BLOB NOT NULL, provider_file_id VARCHAR(128) NOT NULL, tenant_id VARCHAR(36) NOT NULL, site_id VARCHAR(255) NOT NULL, drive_id VARCHAR(255) NOT NULL, item_id VARCHAR(255) NOT NULL, source_etag VARCHAR(255) DEFAULT NULL, content_hash VARCHAR(64) NOT NULL, source_version INTEGER NOT NULL, acl_version INTEGER NOT NULL, classification VARCHAR(16) NOT NULL, status VARCHAR(24) NOT NULL, error_code VARCHAR(64) DEFAULT NULL, imported_at DATETIME NOT NULL, synced_at DATETIME DEFAULT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_RAG_DOCUMENT_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_DOCUMENT_ASSISTANT FOREIGN KEY(assistant_id) REFERENCES rag_assistant_binding(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_DOCUMENT_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_DOCUMENT_PROVENANCE FOREIGN KEY(provenance_id) REFERENCES sharepoint_document_provenance(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_RAG_DOCUMENT_ITEM ON rag_remote_document(workspace_id,binding_id,item_id)');
            $this->addSql('CREATE UNIQUE INDEX UNIQ_RAG_PROVIDER_FILE ON rag_remote_document(assistant_id,provider_file_id)');
            $this->addSql('CREATE INDEX IDX_RAG_DOCUMENT_PROVENANCE ON rag_remote_document(provenance_id)');
        }
        if (!$schema->hasTable('rag_remote_operation')) {
            $this->addSql("CREATE TABLE rag_remote_operation (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, assistant_id BLOB NOT NULL, document_id BLOB DEFAULT NULL, provider_operation_id VARCHAR(128) DEFAULT NULL, type VARCHAR(24) NOT NULL, status VARCHAR(24) NOT NULL, idempotency_key VARCHAR(128) NOT NULL, attempt_count INTEGER NOT NULL, ingestion_units INTEGER DEFAULT NULL, next_attempt_at DATETIME DEFAULT NULL, error_code VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, CONSTRAINT FK_RAG_OPERATION_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_OPERATION_ASSISTANT FOREIGN KEY(assistant_id) REFERENCES rag_assistant_binding(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_OPERATION_DOCUMENT FOREIGN KEY(document_id) REFERENCES rag_remote_document(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_RAG_OPERATION_IDEMPOTENCY ON rag_remote_operation(workspace_id,idempotency_key)');
            $this->addSql('CREATE INDEX IDX_RAG_OPERATION_DUE ON rag_remote_operation(workspace_id,status,next_attempt_at)');
        }
        if (!$schema->hasTable('rag_usage_metric')) {
            $this->addSql("CREATE TABLE rag_usage_metric (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, assistant_id BLOB NOT NULL, operation_id BLOB DEFAULT NULL, kind VARCHAR(16) NOT NULL, quantity INTEGER NOT NULL, unit VARCHAR(24) NOT NULL, prompt_tokens INTEGER DEFAULT NULL, latency_ms INTEGER DEFAULT NULL, recorded_at DATETIME NOT NULL, CONSTRAINT FK_RAG_USAGE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_USAGE_ASSISTANT FOREIGN KEY(assistant_id) REFERENCES rag_assistant_binding(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_USAGE_OPERATION FOREIGN KEY(operation_id) REFERENCES rag_remote_operation(id) ON DELETE SET NULL)");
            $this->addSql('CREATE INDEX IDX_RAG_USAGE_WORKSPACE_TIME ON rag_usage_metric(workspace_id,recorded_at)');
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['rag_usage_metric', 'rag_remote_operation', 'rag_remote_document', 'rag_assistant_binding', 'rag_workspace_connection'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
    }
}
