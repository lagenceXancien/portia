<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45600 extends AbstractMigration
{
    public function getDescription(): string { return 'Adds SharePoint source scopes and fail-closed per-user document access decisions.'; }
    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_source_scope')) {
            $this->addSql("CREATE TABLE sharepoint_source_scope (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, tenant_connection_id BINARY(16) NOT NULL, binding_id BINARY(16) NOT NULL, display_name VARCHAR(255) NOT NULL, state VARCHAR(24) NOT NULL, sync_cursor LONGTEXT DEFAULT NULL, last_synced_at DATETIME DEFAULT NULL, error_code VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_SOURCE_BINDING(binding_id), INDEX IDX_SP_SOURCE_WORKSPACE(workspace_id), INDEX IDX_SP_SOURCE_CONNECTION(tenant_connection_id), CONSTRAINT FK_SP_SOURCE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_SOURCE_CONNECTION FOREIGN KEY(tenant_connection_id) REFERENCES microsoft_tenant_connection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_SOURCE_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
        if (!$schema->hasTable('sharepoint_document_user_access')) {
            $this->addSql("CREATE TABLE sharepoint_document_user_access (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, document_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, decision VARCHAR(8) NOT NULL, source_version INT NOT NULL, reason_code VARCHAR(64) NOT NULL, checked_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_USER_DOCUMENT_ACCESS(workspace_id,document_id,user_id), INDEX IDX_SP_ACCESS_DOCUMENT(document_id), INDEX IDX_SP_ACCESS_USER(user_id), CONSTRAINT FK_SP_ACCESS_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_ACCESS_DOCUMENT FOREIGN KEY(document_id) REFERENCES rag_remote_document(id) ON DELETE CASCADE, CONSTRAINT FK_SP_ACCESS_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
    }
    public function down(Schema $schema): void
    {
        foreach (['sharepoint_document_user_access', 'sharepoint_source_scope'] as $table) {
            if ($schema->hasTable($table)) { $this->addSql('DROP TABLE ' . $table); }
        }
    }
}
