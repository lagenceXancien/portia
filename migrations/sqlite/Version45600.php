<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45600 extends AbstractMigration
{
    public function getDescription(): string { return 'Adds SharePoint source scopes and fail-closed per-user document access decisions.'; }
    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_source_scope')) {
            $this->addSql("CREATE TABLE sharepoint_source_scope (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, tenant_connection_id BLOB NOT NULL, binding_id BLOB NOT NULL, display_name VARCHAR(255) NOT NULL, state VARCHAR(24) NOT NULL, sync_cursor CLOB DEFAULT NULL, last_synced_at DATETIME DEFAULT NULL, error_code VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, CONSTRAINT FK_SP_SOURCE_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_SOURCE_CONNECTION FOREIGN KEY(tenant_connection_id) REFERENCES microsoft_tenant_connection(id) ON DELETE CASCADE, CONSTRAINT FK_SP_SOURCE_BINDING FOREIGN KEY(binding_id) REFERENCES sharepoint_binding(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_SOURCE_BINDING ON sharepoint_source_scope(binding_id)');
            $this->addSql('CREATE INDEX IDX_SP_SOURCE_WORKSPACE ON sharepoint_source_scope(workspace_id)');
        }
        if (!$schema->hasTable('sharepoint_document_user_access')) {
            $this->addSql("CREATE TABLE sharepoint_document_user_access (id BLOB NOT NULL PRIMARY KEY, workspace_id BLOB NOT NULL, document_id BLOB NOT NULL, user_id BLOB NOT NULL, decision VARCHAR(8) NOT NULL, source_version INTEGER NOT NULL, reason_code VARCHAR(64) NOT NULL, checked_at DATETIME NOT NULL, CONSTRAINT FK_SP_ACCESS_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_ACCESS_DOCUMENT FOREIGN KEY(document_id) REFERENCES rag_remote_document(id) ON DELETE CASCADE, CONSTRAINT FK_SP_ACCESS_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE)");
            $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_USER_DOCUMENT_ACCESS ON sharepoint_document_user_access(workspace_id,document_id,user_id)');
            $this->addSql('CREATE INDEX IDX_SP_ACCESS_USER ON sharepoint_document_user_access(user_id)');
        }
    }
    public function down(Schema $schema): void
    {
        foreach (['sharepoint_document_user_access', 'sharepoint_source_scope'] as $table) {
            if ($schema->hasTable($table)) { $this->addSql('DROP TABLE ' . $table); }
        }
    }
}
