<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Removes the mandatory local file copy from SharePoint RAG provenance.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('PRAGMA foreign_keys = OFF');
        $this->addSql("CREATE TABLE sharepoint_document_provenance_v2 (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, work_folder_id BLOB NOT NULL, binding_id BLOB NOT NULL, site_connection_id BLOB NOT NULL, drive_selection_id BLOB NOT NULL, data_unit_id BLOB DEFAULT NULL, actor_id BLOB DEFAULT NULL, previous_version_id BLOB DEFAULT NULL, item_id VARCHAR(255) NOT NULL, source_name VARCHAR(255) NOT NULL, web_url VARCHAR(2048) NOT NULL, source_etag VARCHAR(255) DEFAULT NULL, source_ctag VARCHAR(255) DEFAULT NULL, content_hash VARCHAR(64) NOT NULL, source_size BIGINT NOT NULL, mime_type VARCHAR(127) NOT NULL, source_modified_at DATETIME DEFAULT NULL, access_mode VARCHAR(16) NOT NULL, application_id VARCHAR(36) NOT NULL, pipeline_version VARCHAR(32) NOT NULL, source_version INTEGER NOT NULL, state VARCHAR(24) NOT NULL, source_untrusted BOOLEAN NOT NULL, imported_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_SP_PROV_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_FOLDER FOREIGN KEY(work_folder_id) REFERENCES work_folder(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_SITE FOREIGN KEY(site_connection_id) REFERENCES sharepoint_site_connection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_DRIVE FOREIGN KEY(drive_selection_id) REFERENCES sharepoint_drive_selection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_PROV_UNIT FOREIGN KEY(data_unit_id) REFERENCES data_unit(id) ON DELETE SET NULL, CONSTRAINT FK_SP_PROV_ACTOR FOREIGN KEY(actor_id) REFERENCES user(id) ON DELETE SET NULL, CONSTRAINT FK_SP_PROV_PREVIOUS FOREIGN KEY(previous_version_id) REFERENCES sharepoint_document_provenance_v2(id) ON DELETE SET NULL)");
        $this->addSql("INSERT INTO sharepoint_document_provenance_v2 (id,workspace_id,work_folder_id,binding_id,site_connection_id,drive_selection_id,data_unit_id,actor_id,previous_version_id,item_id,source_name,web_url,source_etag,source_ctag,content_hash,source_size,mime_type,source_modified_at,access_mode,application_id,pipeline_version,source_version,state,source_untrusted,imported_at,updated_at) SELECT p.id,p.workspace_id,p.work_folder_id,p.binding_id,p.site_connection_id,p.drive_selection_id,p.data_unit_id,p.actor_id,p.previous_version_id,p.item_id,COALESCE(NULLIF((SELECT d.title FROM data_unit d WHERE d.id = p.data_unit_id), ''), 'Source SharePoint'),p.web_url,p.source_etag,p.source_ctag,p.content_hash,p.source_size,p.mime_type,p.source_modified_at,p.access_mode,p.application_id,p.pipeline_version,p.source_version,p.state,p.source_untrusted,p.imported_at,p.updated_at FROM sharepoint_document_provenance p");
        $this->addSql('DROP TABLE sharepoint_document_provenance');
        $this->addSql('ALTER TABLE sharepoint_document_provenance_v2 RENAME TO sharepoint_document_provenance');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_PROVENANCE_VERSION ON sharepoint_document_provenance(workspace_id,drive_selection_id,item_id,source_version)');
        $this->addSql('CREATE INDEX IDX_SP_PROVENANCE_BINDING ON sharepoint_document_provenance(binding_id)');
        $this->addSql('CREATE INDEX IDX_SP_PROVENANCE_DATA_UNIT ON sharepoint_document_provenance(data_unit_id)');
        $this->addSql('PRAGMA foreign_keys = ON');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'SharePoint documents created after this migration deliberately have no local data unit.');
    }
}
