<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds Gate 2 Graph applications, delegated credentials, envelope token vault, Selected grants and capability controls.';
    }

    public function up(Schema $schema): void
    {
        // Keep retries independent from Doctrine's initial schema snapshot.
        $schemaManager = $this->connection->createSchemaManager();
        $columns = $schemaManager->tablesExist(['microsoft_tenant_connection'])
            ? $schemaManager->listTableColumns('microsoft_tenant_connection')
            : [];
        if (!isset($columns['delegated_client_id'])) {
            $this->addSql('ALTER TABLE microsoft_tenant_connection ADD COLUMN delegated_client_id VARCHAR(36) DEFAULT NULL');
        }
        if (!isset($columns['service_client_id'])) {
            $this->addSql('ALTER TABLE microsoft_tenant_connection ADD COLUMN service_client_id VARCHAR(36) DEFAULT NULL');
        }

        if (!$schema->hasTable('microsoft_delegated_credential')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_delegated_credential (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    tenant_connection_id BLOB NOT NULL,
    identity_id BLOB NOT NULL,
    client_id VARCHAR(36) NOT NULL,
    state VARCHAR(24) NOT NULL,
    credential_version INTEGER DEFAULT 1 NOT NULL,
    consent_version INTEGER NOT NULL,
    authz_version INTEGER NOT NULL,
    lock_version INTEGER DEFAULT 1 NOT NULL,
    expires_at DATETIME DEFAULT NULL,
    revoked_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT FK_MS_DELEGATED_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_DELEGATED_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_DELEGATED_IDENTITY FOREIGN KEY (identity_id) REFERENCES microsoft_workspace_identity (id) ON DELETE CASCADE
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_DELEGATED_IDENTITY_APP ON microsoft_delegated_credential (tenant_connection_id, identity_id, client_id)');
            $this->addSql('CREATE INDEX IDX_MS_DELEGATED_WORKSPACE ON microsoft_delegated_credential (workspace_id)');
        }

        if (!$schema->hasTable('microsoft_token_secret')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_token_secret (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    credential_id BLOB NOT NULL,
    token_ciphertext CLOB NOT NULL,
    token_nonce VARCHAR(64) NOT NULL,
    wrapped_data_key VARCHAR(255) NOT NULL,
    key_nonce VARCHAR(64) NOT NULL,
    master_key_version VARCHAR(64) NOT NULL,
    aad_version INTEGER DEFAULT 1 NOT NULL,
    secret_version INTEGER DEFAULT 1 NOT NULL,
    destroyed_at DATETIME DEFAULT NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT FK_MS_TOKEN_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_TOKEN_CREDENTIAL FOREIGN KEY (credential_id) REFERENCES microsoft_delegated_credential (id) ON DELETE CASCADE
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_TOKEN_CREDENTIAL ON microsoft_token_secret (credential_id)');
            $this->addSql('CREATE INDEX IDX_MS_TOKEN_WORKSPACE ON microsoft_token_secret (workspace_id)');
        }

        if (!$schema->hasTable('microsoft_selected_grant')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_selected_grant (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    tenant_connection_id BLOB NOT NULL,
    client_id VARCHAR(36) NOT NULL,
    site_id VARCHAR(255) NOT NULL,
    mode VARCHAR(16) NOT NULL,
    required_role VARCHAR(16) NOT NULL,
    state VARCHAR(16) NOT NULL,
    observed_role VARCHAR(16) DEFAULT NULL,
    last_checked_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL,
    CONSTRAINT FK_MS_GRANT_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_GRANT_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_SELECTED_GRANT ON microsoft_selected_grant (tenant_connection_id, client_id, site_id)');
            $this->addSql('CREATE INDEX IDX_MS_GRANT_WORKSPACE ON microsoft_selected_grant (workspace_id)');
        }

        if (!$schema->hasTable('microsoft_capability_control')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_capability_control (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    tenant_connection_id BLOB DEFAULT NULL,
    tenant_id VARCHAR(36) NOT NULL,
    capability VARCHAR(16) NOT NULL,
    enabled BOOLEAN NOT NULL,
    version INTEGER DEFAULT 1 NOT NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT FK_MS_CAPABILITY_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_CAPABILITY_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_CAPABILITY_SCOPE ON microsoft_capability_control (workspace_id, tenant_connection_id, capability)');
            $this->addSql('CREATE INDEX IDX_MS_CAPABILITY_TENANT ON microsoft_capability_control (tenant_id)');
        }
    }

    public function down(Schema $schema): void
    {
        foreach (
            [
            'microsoft_capability_control',
            'microsoft_selected_grant',
            'microsoft_token_secret',
            'microsoft_delegated_credential',
            ] as $table
        ) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
    }
}
