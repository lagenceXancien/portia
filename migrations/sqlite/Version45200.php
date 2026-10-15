<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds Gate 4 SharePoint import jobs and versioned RAG provenance.';
    }
    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_document_provenance')) {
            $this->addSql("CREATE TABLE sharepoint_document_provenance (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, work_folder_id BLOB NOT NULL, binding_id BLOB NOT NULL, site_connection_id BLOB NOT NULL, drive_selection_id BLOB NOT NULL, data_unit_id BLOB NOT NULL, actor_id BLOB DEFAULT NULL, previous_version_id BLOB DEFAULT NULL, item_id VARCHAR(255) NOT NULL, web_url VARCHAR(2048) NOT NULL, source_etag VARCHAR(255) DEFAULT NULL, source_ctag VARCHAR(255) DEFAULT NULL, content_hash VARCHAR(64) NOT NULL, source_size BIGINT NOT NULL, mime_type VARCHAR(127) NOT NULL, source_modified_at DATETIME DEFAULT NULL, access_mode VARCHAR(16) NOT NULL, application_id VARCHAR(36) NOT NULL, pipeline_version VARCHAR(32) NOT NULL, source_version INTEGER NOT NULL, state VARCHAR(24) NOT NULL, source_untrusted BOOLEAN NOT NULL, imported_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_SP_PROV_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_FOLDER FOREIGN KEY(work_folder_id) REFERENCES work_folder(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_SITE FOREIGN KEY(site_connection_id) REFERENCES sharepoint_site_connection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_DRIVE FOREIGN KEY(drive_selection_id) REFERENCES sharepoint_drive_selection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_UNIT FOREIGN KEY(data_unit_id) REFERENCES data_unit(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE SET NULL, CONSTRAINT FK_SP_PROV_PREVIOUS FOREIGN KEY(previous_version_id) REFERENCES sharepoint_document_provenance(id) ON DELETE SET NULL)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_PROVENANCE_VERSION ON sharepoint_document_provenance(workspace_id,drive_selection_id,item_id,source_version)');
            $this->addSql('CREATE INDEX IDX_SP_PROVENANCE_BINDING ON sharepoint_document_provenance(binding_id)');
        }
        if (!$schema->hasTable('sharepoint_import_job')) {
            $this->addSql("CREATE TABLE sharepoint_import_job (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, binding_id BLOB NOT NULL, actor_id BLOB DEFAULT NULL, data_unit_id BLOB DEFAULT NULL, provenance_id BLOB DEFAULT NULL, item_id VARCHAR(255) NOT NULL, expected_etag VARCHAR(255) DEFAULT NULL, source_name VARCHAR(255) NOT NULL, source_mime VARCHAR(127) NOT NULL, source_size BIGINT NOT NULL, source_web_url VARCHAR(2048) NOT NULL, source_ctag VARCHAR(255) DEFAULT NULL, source_modified_at DATETIME DEFAULT NULL, idempotency_key VARCHAR(128) NOT NULL, state VARCHAR(16) NOT NULL, error_code VARCHAR(64) DEFAULT NULL, attempt_count INTEGER NOT NULL, downloaded_bytes BIGINT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, next_attempt_at DATETIME DEFAULT NULL, CONSTRAINT FK_SP_IMPORT_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_IMPORT_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_IMPORT_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE SET NULL, CONSTRAINT FK_SP_IMPORT_UNIT FOREIGN KEY(data_unit_id) REFERENCES data_unit(id) ON DELETE SET NULL, CONSTRAINT FK_SP_IMPORT_PROVENANCE FOREIGN KEY(provenance_id) REFERENCES sharepoint_document_provenance(id) ON DELETE SET NULL)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_IMPORT_IDEMPOTENCY ON sharepoint_import_job(workspace_id,idempotency_key)');
            $this->addSql('CREATE INDEX IDX_SP_IMPORT_STATE ON sharepoint_import_job(workspace_id,state,created_at)');
            $this->addSql('CREATE INDEX IDX_SP_IMPORT_RETRY ON sharepoint_import_job(state,next_attempt_at)');
        }
    }
    public function down(Schema $schema): void
    {
        foreach (['sharepoint_import_job','sharepoint_document_provenance'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
    }
}
