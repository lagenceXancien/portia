<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
            $this->addSql("CREATE TABLE sharepoint_write_confirmation (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, binding_id BLOB NOT NULL, actor_id BLOB NOT NULL, action VARCHAR(24) NOT NULL, payload_hash VARCHAR(64) NOT NULL, token_hash VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, consumed_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, CONSTRAINT FK_SP_WRITE_CONFIRM_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_CONFIRM_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_CONFIRM_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_WRITE_CONFIRM_TOKEN ON sharepoint_write_confirmation(token_hash)');
            $this->addSql('CREATE INDEX IDX_SP_WRITE_CONFIRM_SCOPE ON sharepoint_write_confirmation(workspace_id,expires_at)');
        }
        if (!$schema->hasTable('sharepoint_write_operation')) {
            $this->addSql("CREATE TABLE sharepoint_write_operation (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, binding_id BLOB NOT NULL, actor_id BLOB DEFAULT NULL, source_unit_id BLOB DEFAULT NULL, action VARCHAR(24) NOT NULL, state VARCHAR(24) NOT NULL, parent_item_id VARCHAR(255) NOT NULL, target_name VARCHAR(255) NOT NULL, source_hash VARCHAR(64) DEFAULT NULL, source_mime VARCHAR(127) DEFAULT NULL, source_size BIGINT NOT NULL, idempotency_key VARCHAR(128) NOT NULL, result_item_id VARCHAR(255) DEFAULT NULL, result_etag VARCHAR(255) DEFAULT NULL, result_web_url VARCHAR(2048) DEFAULT NULL, uploaded_bytes BIGINT NOT NULL, chunk_count INTEGER NOT NULL, error_code VARCHAR(64) DEFAULT NULL, upload_session_ciphertext CLOB DEFAULT NULL, upload_session_nonce VARCHAR(64) DEFAULT NULL, upload_session_wrapped_key CLOB DEFAULT NULL, upload_session_key_nonce VARCHAR(64) DEFAULT NULL, upload_session_key_version VARCHAR(64) DEFAULT NULL, upload_session_expires_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, CONSTRAINT FK_SP_WRITE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE SET NULL, CONSTRAINT FK_SP_WRITE_UNIT FOREIGN KEY(source_unit_id) REFERENCES data_unit(id) ON DELETE SET NULL)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_WRITE_IDEMPOTENCY ON sharepoint_write_operation(workspace_id,idempotency_key)');
            $this->addSql('CREATE INDEX IDX_SP_WRITE_STATE ON sharepoint_write_operation(workspace_id,state,created_at)');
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
