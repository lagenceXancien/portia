<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            $this->addSql("CREATE TABLE sharepoint_document_provenance (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, work_folder_id BINARY(16) NOT NULL, binding_id BINARY(16) NOT NULL, site_connection_id BINARY(16) NOT NULL, drive_selection_id BINARY(16) NOT NULL, data_unit_id BINARY(16) NOT NULL, actor_id BINARY(16) DEFAULT NULL, previous_version_id BINARY(16) DEFAULT NULL, item_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, web_url VARCHAR(2048) NOT NULL, source_etag VARCHAR(255) DEFAULT NULL, source_ctag VARCHAR(255) DEFAULT NULL, content_hash VARCHAR(64) COLLATE utf8mb4_bin NOT NULL, source_size BIGINT NOT NULL, mime_type VARCHAR(127) NOT NULL, source_modified_at DATETIME DEFAULT NULL, access_mode VARCHAR(16) NOT NULL, application_id VARCHAR(36) COLLATE utf8mb4_bin NOT NULL, pipeline_version VARCHAR(32) NOT NULL, source_version INT NOT NULL, state VARCHAR(24) NOT NULL, source_untrusted TINYINT(1) NOT NULL, imported_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_PROVENANCE_VERSION(workspace_id,drive_selection_id,item_id,source_version), INDEX IDX_SP_PROVENANCE_BINDING(binding_id), INDEX IDX_SP_PROVENANCE_DATA_UNIT(data_unit_id), CONSTRAINT FK_SP_PROV_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_FOLDER FOREIGN KEY(work_folder_id) REFERENCES work_folder(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_SITE FOREIGN KEY(site_connection_id) REFERENCES sharepoint_site_connection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_DRIVE FOREIGN KEY(drive_selection_id) REFERENCES sharepoint_drive_selection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_UNIT FOREIGN KEY(data_unit_id) REFERENCES data_unit(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE SET NULL, CONSTRAINT FK_SP_PROV_PREVIOUS FOREIGN KEY(previous_version_id) REFERENCES sharepoint_document_provenance(id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('sharepoint_import_job')) {
            $this->addSql("CREATE TABLE sharepoint_import_job (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, binding_id BINARY(16) NOT NULL, actor_id BINARY(16) DEFAULT NULL, data_unit_id BINARY(16) DEFAULT NULL, provenance_id BINARY(16) DEFAULT NULL, item_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, expected_etag VARCHAR(255) DEFAULT NULL, source_name VARCHAR(255) NOT NULL, source_mime VARCHAR(127) NOT NULL, source_size BIGINT NOT NULL, source_web_url VARCHAR(2048) NOT NULL, source_ctag VARCHAR(255) DEFAULT NULL, source_modified_at DATETIME DEFAULT NULL, idempotency_key VARCHAR(128) COLLATE utf8mb4_bin NOT NULL, state VARCHAR(16) NOT NULL, error_code VARCHAR(64) DEFAULT NULL, attempt_count INT NOT NULL, downloaded_bytes BIGINT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, next_attempt_at DATETIME DEFAULT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_IMPORT_IDEMPOTENCY(workspace_id,idempotency_key), INDEX IDX_SP_IMPORT_STATE(workspace_id,state,created_at), INDEX IDX_SP_IMPORT_RETRY(state,next_attempt_at), CONSTRAINT FK_SP_IMPORT_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_IMPORT_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_IMPORT_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE SET NULL, CONSTRAINT FK_SP_IMPORT_UNIT FOREIGN KEY(data_unit_id) REFERENCES data_unit(id) ON DELETE SET NULL, CONSTRAINT FK_SP_IMPORT_PROVENANCE FOREIGN KEY(provenance_id) REFERENCES sharepoint_document_provenance(id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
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
