<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            $this->addSql("CREATE TABLE sharepoint_site_connection (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, tenant_connection_id BINARY(16) NOT NULL, site_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, web_url VARCHAR(2048) NOT NULL, hostname VARCHAR(255) NOT NULL, state VARCHAR(16) NOT NULL, delegated_role VARCHAR(16) DEFAULT NULL, service_role VARCHAR(16) DEFAULT NULL, health_reason VARCHAR(64) DEFAULT NULL, version INT DEFAULT 1 NOT NULL, last_verified_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_SITE_WORKSPACE(workspace_id,site_id), INDEX IDX_SP_SITE_CONNECTION(tenant_connection_id), CONSTRAINT FK_SP_SITE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_SITE_CONNECTION FOREIGN KEY(tenant_connection_id) REFERENCES microsoft_tenant_connection(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('sharepoint_drive_selection')) {
            $this->addSql("CREATE TABLE sharepoint_drive_selection (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, site_connection_id BINARY(16) NOT NULL, drive_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, display_name VARCHAR(255) NOT NULL, web_url VARCHAR(2048) NOT NULL, root_item_id VARCHAR(255) COLLATE utf8mb4_bin DEFAULT NULL, root_etag VARCHAR(255) DEFAULT NULL, state VARCHAR(16) NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_DRIVE_SITE(site_connection_id), INDEX IDX_SP_DRIVE_WORKSPACE(workspace_id), CONSTRAINT FK_SP_DRIVE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_DRIVE_SITE FOREIGN KEY(site_connection_id) REFERENCES sharepoint_site_connection(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('sharepoint_binding')) {
            $this->addSql("CREATE TABLE sharepoint_binding (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, work_folder_id BINARY(16) NOT NULL, site_connection_id BINARY(16) NOT NULL, drive_selection_id BINARY(16) NOT NULL, folder_item_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, display_path VARCHAR(1024) NOT NULL, etag VARCHAR(255) DEFAULT NULL, ctag VARCHAR(255) DEFAULT NULL, state VARCHAR(16) NOT NULL, last_access_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_BINDING_WORK_FOLDER(work_folder_id), INDEX IDX_SP_BINDING_WORKSPACE(workspace_id), INDEX IDX_SP_BINDING_SITE(site_connection_id), CONSTRAINT FK_SP_BINDING_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_BINDING_FOLDER FOREIGN KEY(work_folder_id) REFERENCES work_folder(id) ON DELETE CASCADE, CONSTRAINT FK_SP_BINDING_SITE FOREIGN KEY(site_connection_id) REFERENCES sharepoint_site_connection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_BINDING_DRIVE FOREIGN KEY(drive_selection_id) REFERENCES sharepoint_drive_selection(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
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
