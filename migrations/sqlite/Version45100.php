<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds Gate 3 workspace-scoped SharePoint sites, drives and WorkFolder bindings.';
    }
    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_site_connection')) {
            $this->addSql("CREATE TABLE sharepoint_site_connection (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, tenant_connection_id BLOB NOT NULL, site_id VARCHAR(255) NOT NULL, web_url VARCHAR(2048) NOT NULL, hostname VARCHAR(255) NOT NULL, state VARCHAR(16) NOT NULL, delegated_role VARCHAR(16) DEFAULT NULL, service_role VARCHAR(16) DEFAULT NULL, health_reason VARCHAR(64) DEFAULT NULL, version INTEGER DEFAULT 1 NOT NULL, last_verified_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_SP_SITE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_SITE_CONNECTION FOREIGN KEY(tenant_connection_id) REFERENCES microsoft_tenant_connection(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_SITE_WORKSPACE ON sharepoint_site_connection(workspace_id,site_id)');
            $this->addSql('CREATE INDEX IDX_SP_SITE_CONNECTION ON sharepoint_site_connection(tenant_connection_id)');
        }
        if (!$schema->hasTable('sharepoint_drive_selection')) {
            $this->addSql("CREATE TABLE sharepoint_drive_selection (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, site_connection_id BLOB NOT NULL, drive_id VARCHAR(255) NOT NULL, display_name VARCHAR(255) NOT NULL, web_url VARCHAR(2048) NOT NULL, root_item_id VARCHAR(255) DEFAULT NULL, root_etag VARCHAR(255) DEFAULT NULL, state VARCHAR(16) NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_SP_DRIVE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_DRIVE_SITE FOREIGN KEY(site_connection_id) REFERENCES sharepoint_site_connection(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_DRIVE_SITE ON sharepoint_drive_selection(site_connection_id)');
            $this->addSql('CREATE INDEX IDX_SP_DRIVE_WORKSPACE ON sharepoint_drive_selection(workspace_id)');
        }
        if (!$schema->hasTable('sharepoint_binding')) {
            $this->addSql("CREATE TABLE sharepoint_binding (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, work_folder_id BLOB NOT NULL, site_connection_id BLOB NOT NULL, drive_selection_id BLOB NOT NULL, folder_item_id VARCHAR(255) NOT NULL, display_path VARCHAR(1024) NOT NULL, etag VARCHAR(255) DEFAULT NULL, ctag VARCHAR(255) DEFAULT NULL, state VARCHAR(16) NOT NULL, last_access_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_SP_BINDING_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_BINDING_FOLDER FOREIGN KEY(work_folder_id) REFERENCES work_folder(id) ON DELETE CASCADE, CONSTRAINT FK_SP_BINDING_SITE FOREIGN KEY(site_connection_id) REFERENCES sharepoint_site_connection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_BINDING_DRIVE FOREIGN KEY(drive_selection_id) REFERENCES sharepoint_drive_selection(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_BINDING_WORK_FOLDER ON sharepoint_binding(work_folder_id)');
            $this->addSql('CREATE INDEX IDX_SP_BINDING_WORKSPACE ON sharepoint_binding(workspace_id)');
            $this->addSql('CREATE INDEX IDX_SP_BINDING_SITE ON sharepoint_binding(site_connection_id)');
        }
    }
    public function down(Schema $schema): void
    {
        foreach (['sharepoint_binding','sharepoint_drive_selection','sharepoint_site_connection'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
    }
}
