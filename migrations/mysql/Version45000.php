<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        // Doctrine's dry-run executes the whole plan against the initial
        // snapshot. Query the live schema as well so both a fresh dry-run and
        // a retry after non-transactional MySQL DDL remain supported.
        $schemaManager = $this->connection->createSchemaManager();
        $columns = $schemaManager->tablesExist(['microsoft_tenant_connection'])
            ? $schemaManager->listTableColumns('microsoft_tenant_connection')
            : [];
        if (!isset($columns['delegated_client_id'])) {
            $this->addSql('ALTER TABLE microsoft_tenant_connection ADD delegated_client_id VARCHAR(36) DEFAULT NULL');
        }
        if (!isset($columns['service_client_id'])) {
            $this->addSql('ALTER TABLE microsoft_tenant_connection ADD service_client_id VARCHAR(36) DEFAULT NULL');
        }

        if (!$schema->hasTable('microsoft_delegated_credential')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_delegated_credential (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    tenant_connection_id BINARY(16) NOT NULL,
    identity_id BINARY(16) NOT NULL,
    client_id VARCHAR(36) NOT NULL,
    state VARCHAR(24) NOT NULL,
    credential_version INT DEFAULT 1 NOT NULL,
    consent_version INT NOT NULL,
    authz_version INT NOT NULL,
    lock_version INT DEFAULT 1 NOT NULL,
    expires_at DATETIME DEFAULT NULL,
    revoked_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_MS_DELEGATED_IDENTITY_APP (tenant_connection_id, identity_id, client_id),
    INDEX IDX_MS_DELEGATED_WORKSPACE (workspace_id),
    CONSTRAINT FK_MS_DELEGATED_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_DELEGATED_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_DELEGATED_IDENTITY FOREIGN KEY (identity_id) REFERENCES microsoft_workspace_identity (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('microsoft_token_secret')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_token_secret (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    credential_id BINARY(16) NOT NULL,
    token_ciphertext LONGTEXT NOT NULL,
    token_nonce VARCHAR(64) NOT NULL,
    wrapped_data_key VARCHAR(255) NOT NULL,
    key_nonce VARCHAR(64) NOT NULL,
    master_key_version VARCHAR(64) NOT NULL,
    aad_version INT DEFAULT 1 NOT NULL,
    secret_version INT DEFAULT 1 NOT NULL,
    destroyed_at DATETIME DEFAULT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_MS_TOKEN_CREDENTIAL (credential_id),
    INDEX IDX_MS_TOKEN_WORKSPACE (workspace_id),
    CONSTRAINT FK_MS_TOKEN_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_TOKEN_CREDENTIAL FOREIGN KEY (credential_id) REFERENCES microsoft_delegated_credential (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('microsoft_selected_grant')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_selected_grant (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    tenant_connection_id BINARY(16) NOT NULL,
    client_id VARCHAR(36) NOT NULL,
    site_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
    mode VARCHAR(16) NOT NULL,
    required_role VARCHAR(16) NOT NULL,
    state VARCHAR(16) NOT NULL,
    observed_role VARCHAR(16) DEFAULT NULL,
    last_checked_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_MS_SELECTED_GRANT (tenant_connection_id, client_id, site_id),
    INDEX IDX_MS_GRANT_WORKSPACE (workspace_id),
    CONSTRAINT FK_MS_GRANT_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_GRANT_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('microsoft_capability_control')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_capability_control (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    tenant_connection_id BINARY(16) DEFAULT NULL,
    tenant_id VARCHAR(36) NOT NULL,
    capability VARCHAR(16) NOT NULL,
    enabled TINYINT(1) NOT NULL,
    version INT DEFAULT 1 NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_MS_CAPABILITY_SCOPE (workspace_id, tenant_connection_id, capability),
    INDEX IDX_MS_CAPABILITY_TENANT (tenant_id),
    CONSTRAINT FK_MS_CAPABILITY_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_CAPABILITY_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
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
