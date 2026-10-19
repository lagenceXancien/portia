<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds Gate 5 one-time confirmations and SharePoint write operations.';
    }
    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_write_confirmation')) {
            $this->addSql("CREATE TABLE sharepoint_write_confirmation (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, binding_id BINARY(16) NOT NULL, actor_id BINARY(16) NOT NULL, action VARCHAR(24) NOT NULL, payload_hash VARCHAR(64) COLLATE utf8mb4_bin NOT NULL, token_hash VARCHAR(64) COLLATE utf8mb4_bin NOT NULL, expires_at DATETIME NOT NULL, consumed_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_WRITE_CONFIRM_TOKEN(token_hash), INDEX IDX_SP_WRITE_CONFIRM_SCOPE(workspace_id,expires_at), CONSTRAINT FK_SP_WRITE_CONFIRM_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_CONFIRM_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_CONFIRM_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('sharepoint_write_operation')) {
            $this->addSql("CREATE TABLE sharepoint_write_operation (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, binding_id BINARY(16) NOT NULL, actor_id BINARY(16) DEFAULT NULL, source_unit_id BINARY(16) DEFAULT NULL, action VARCHAR(24) NOT NULL, state VARCHAR(24) NOT NULL, parent_item_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, target_name VARCHAR(255) NOT NULL, source_hash VARCHAR(64) COLLATE utf8mb4_bin DEFAULT NULL, source_mime VARCHAR(127) DEFAULT NULL, source_size BIGINT NOT NULL, idempotency_key VARCHAR(128) COLLATE utf8mb4_bin NOT NULL, result_item_id VARCHAR(255) COLLATE utf8mb4_bin DEFAULT NULL, result_etag VARCHAR(255) DEFAULT NULL, result_web_url VARCHAR(2048) DEFAULT NULL, uploaded_bytes BIGINT NOT NULL, chunk_count INT NOT NULL, error_code VARCHAR(64) DEFAULT NULL, upload_session_ciphertext LONGTEXT DEFAULT NULL, upload_session_nonce VARCHAR(64) DEFAULT NULL, upload_session_wrapped_key LONGTEXT DEFAULT NULL, upload_session_key_nonce VARCHAR(64) DEFAULT NULL, upload_session_key_version VARCHAR(64) DEFAULT NULL, upload_session_expires_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_WRITE_IDEMPOTENCY(workspace_id,idempotency_key), INDEX IDX_SP_WRITE_STATE(workspace_id,state,created_at), CONSTRAINT FK_SP_WRITE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE SET NULL, CONSTRAINT FK_SP_WRITE_UNIT FOREIGN KEY(source_unit_id) REFERENCES data_unit(id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
    }
    public function down(Schema $schema): void
    {
        foreach (['sharepoint_write_operation', 'sharepoint_write_confirmation'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
    }
}
