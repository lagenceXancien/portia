<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            $this->addSql("CREATE TABLE rag_workspace_connection (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, provider VARCHAR(24) NOT NULL, region VARCHAR(8) NOT NULL, status VARCHAR(16) NOT NULL, enabled TINYINT(1) NOT NULL, feature_flags JSON NOT NULL, circuit_state VARCHAR(16) NOT NULL, circuit_failures INT NOT NULL, circuit_opened_at DATETIME DEFAULT NULL, error_code VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_RAG_CONNECTION_PROVIDER(workspace_id,provider), CONSTRAINT FK_RAG_CONNECTION_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('rag_assistant_binding')) {
            $this->addSql("CREATE TABLE rag_assistant_binding (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, connection_id BINARY(16) NOT NULL, assistant_name VARCHAR(63) COLLATE utf8mb4_bin NOT NULL, data_host VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, region VARCHAR(8) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, synced_at DATETIME DEFAULT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_RAG_ASSISTANT_WORKSPACE(workspace_id), UNIQUE INDEX UNIQ_RAG_ASSISTANT_REMOTE(assistant_name), INDEX IDX_RAG_ASSISTANT_CONNECTION(connection_id), CONSTRAINT FK_RAG_ASSISTANT_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_ASSISTANT_CONNECTION FOREIGN KEY(connection_id) REFERENCES rag_workspace_connection(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('rag_remote_document')) {
            $this->addSql("CREATE TABLE rag_remote_document (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, assistant_id BINARY(16) NOT NULL, binding_id BINARY(16) NOT NULL, provenance_id BINARY(16) NOT NULL, provider_file_id VARCHAR(128) COLLATE utf8mb4_bin NOT NULL, tenant_id VARCHAR(36) COLLATE utf8mb4_bin NOT NULL, site_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, drive_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, item_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, source_etag VARCHAR(255) DEFAULT NULL, content_hash VARCHAR(64) COLLATE utf8mb4_bin NOT NULL, source_version INT NOT NULL, acl_version INT NOT NULL, classification VARCHAR(16) NOT NULL, status VARCHAR(24) NOT NULL, error_code VARCHAR(64) DEFAULT NULL, imported_at DATETIME NOT NULL, synced_at DATETIME DEFAULT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_RAG_DOCUMENT_ITEM(workspace_id,binding_id,item_id), UNIQUE INDEX UNIQ_RAG_PROVIDER_FILE(assistant_id,provider_file_id), INDEX IDX_RAG_DOCUMENT_PROVENANCE(provenance_id), CONSTRAINT FK_RAG_DOCUMENT_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_DOCUMENT_ASSISTANT FOREIGN KEY(assistant_id) REFERENCES rag_assistant_binding(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_DOCUMENT_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_DOCUMENT_PROVENANCE FOREIGN KEY(provenance_id) REFERENCES sharepoint_document_provenance(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('rag_remote_operation')) {
            $this->addSql("CREATE TABLE rag_remote_operation (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, assistant_id BINARY(16) NOT NULL, document_id BINARY(16) DEFAULT NULL, provider_operation_id VARCHAR(128) COLLATE utf8mb4_bin DEFAULT NULL, type VARCHAR(24) NOT NULL, status VARCHAR(24) NOT NULL, idempotency_key VARCHAR(128) COLLATE utf8mb4_bin NOT NULL, attempt_count INT NOT NULL, ingestion_units INT DEFAULT NULL, next_attempt_at DATETIME DEFAULT NULL, error_code VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_RAG_OPERATION_IDEMPOTENCY(workspace_id,idempotency_key), INDEX IDX_RAG_OPERATION_DUE(workspace_id,status,next_attempt_at), INDEX IDX_RAG_OPERATION_ASSISTANT(assistant_id), INDEX IDX_RAG_OPERATION_DOCUMENT(document_id), CONSTRAINT FK_RAG_OPERATION_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_OPERATION_ASSISTANT FOREIGN KEY(assistant_id) REFERENCES rag_assistant_binding(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_OPERATION_DOCUMENT FOREIGN KEY(document_id) REFERENCES rag_remote_document(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('rag_usage_metric')) {
            $this->addSql("CREATE TABLE rag_usage_metric (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, assistant_id BINARY(16) NOT NULL, operation_id BINARY(16) DEFAULT NULL, kind VARCHAR(16) NOT NULL, quantity INT NOT NULL, unit VARCHAR(24) NOT NULL, prompt_tokens INT DEFAULT NULL, latency_ms INT DEFAULT NULL, recorded_at DATETIME NOT NULL, PRIMARY KEY(id), INDEX IDX_RAG_USAGE_WORKSPACE_TIME(workspace_id,recorded_at), INDEX IDX_RAG_USAGE_ASSISTANT(assistant_id), INDEX IDX_RAG_USAGE_OPERATION(operation_id), CONSTRAINT FK_RAG_USAGE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_USAGE_ASSISTANT FOREIGN KEY(assistant_id) REFERENCES rag_assistant_binding(id) ON DELETE CASCADE, CONSTRAINT FK_RAG_USAGE_OPERATION FOREIGN KEY(operation_id) REFERENCES rag_remote_operation(id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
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
