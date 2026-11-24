<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Ranger dans SharePoint » (24/11): a write remembers its library and may go to a
 * folder chosen in it, outside any binding; a Projet remembers its default
 * SharePoint folder. SQLite cannot relax a NOT NULL column: the table is rebuilt.
 */
final class Version46940 extends AbstractMigration
{
    private const COLUMNS = 'id, workspace_id, binding_id, actor_id, source_unit_id, action, state, parent_item_id, target_name, source_hash, source_mime, source_size, idempotency_key, result_item_id, result_etag, result_web_url, uploaded_bytes, chunk_count, error_code, upload_session_ciphertext, upload_session_nonce, upload_session_wrapped_key, upload_session_key_nonce, upload_session_key_version, upload_session_expires_at, created_at, updated_at, completed_at';

    public function getDescription(): string
    {
        return 'SharePoint writes to a chosen folder of a library; default SharePoint folder of a project.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('sharepoint_write_operation')
            && !$schema->getTable('sharepoint_write_operation')->hasColumn('drive_selection_id')) {
            $this->addSql('ALTER TABLE sharepoint_write_operation RENAME TO sharepoint_write_operation_old');
            $this->addSql('DROP INDEX IF EXISTS UNIQ_SP_WRITE_IDEMPOTENCY');
            $this->addSql('DROP INDEX IF EXISTS IDX_SP_WRITE_STATE');
            $this->addSql("CREATE TABLE sharepoint_write_operation (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, binding_id BLOB DEFAULT NULL, drive_selection_id BLOB DEFAULT NULL, actor_id BLOB DEFAULT NULL, source_unit_id BLOB DEFAULT NULL, action VARCHAR(24) NOT NULL, state VARCHAR(24) NOT NULL, parent_item_id VARCHAR(255) NOT NULL, target_name VARCHAR(255) NOT NULL, source_hash VARCHAR(64) DEFAULT NULL, source_mime VARCHAR(127) DEFAULT NULL, source_size BIGINT NOT NULL, idempotency_key VARCHAR(128) NOT NULL, result_item_id VARCHAR(255) DEFAULT NULL, result_etag VARCHAR(255) DEFAULT NULL, result_web_url VARCHAR(2048) DEFAULT NULL, uploaded_bytes BIGINT NOT NULL, chunk_count INTEGER NOT NULL, error_code VARCHAR(64) DEFAULT NULL, upload_session_ciphertext CLOB DEFAULT NULL, upload_session_nonce VARCHAR(64) DEFAULT NULL, upload_session_wrapped_key CLOB DEFAULT NULL, upload_session_key_nonce VARCHAR(64) DEFAULT NULL, upload_session_key_version VARCHAR(64) DEFAULT NULL, upload_session_expires_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, CONSTRAINT FK_SP_WRITE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_DRIVE FOREIGN KEY(drive_selection_id) REFERENCES sharepoint_drive_selection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_WRITE_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE SET NULL, CONSTRAINT FK_SP_WRITE_UNIT FOREIGN KEY(source_unit_id) REFERENCES data_unit(id) ON DELETE SET NULL)");
            $this->addSql('INSERT INTO sharepoint_write_operation (' . self::COLUMNS . ', drive_selection_id) SELECT o.' . str_replace(', ', ', o.', self::COLUMNS) . ', b.drive_selection_id FROM sharepoint_write_operation_old o LEFT JOIN sharepoint_binding b ON b.id = o.binding_id');
            $this->addSql('DROP TABLE sharepoint_write_operation_old');
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_WRITE_IDEMPOTENCY ON sharepoint_write_operation(workspace_id,idempotency_key)');
            $this->addSql('CREATE INDEX IDX_SP_WRITE_STATE ON sharepoint_write_operation(workspace_id,state,created_at)');
            $this->addSql('CREATE INDEX IDX_SP_WRITE_DRIVE ON sharepoint_write_operation(drive_selection_id)');
        }
        if (!$schema->hasTable('sharepoint_filing_default')) {
            $this->addSql('CREATE TABLE sharepoint_filing_default (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, work_folder_id BLOB NOT NULL, drive_selection_id BLOB NOT NULL, folder_item_id VARCHAR(255) NOT NULL, display_path VARCHAR(1024) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_SP_FILING_DEFAULT_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_FILING_DEFAULT_FOLDER FOREIGN KEY(work_folder_id) REFERENCES work_folder(id) ON DELETE CASCADE, CONSTRAINT FK_SP_FILING_DEFAULT_DRIVE FOREIGN KEY(drive_selection_id) REFERENCES sharepoint_drive_selection(id) ON DELETE CASCADE)');
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_FILING_DEFAULT_FOLDER ON sharepoint_filing_default(work_folder_id)');
            $this->addSql('CREATE INDEX IDX_SP_FILING_DEFAULT_DRIVE ON sharepoint_filing_default(drive_selection_id)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('sharepoint_filing_default')) {
            $this->addSql('DROP TABLE sharepoint_filing_default');
        }
        // The rebuilt write table stays: an older version reads it, a binding-less row is simply never found.
    }
}
