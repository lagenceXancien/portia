<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use RuntimeException;

final class Version44900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds Gate 1 Microsoft Entra identities, workspace memberships, onboarding and OAuth bindings.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->makeUserEmailNullable($schema);

        $user = $schema->getTable('user');
        if (!$user->hasColumn('account_origin')) {
            $this->addSql("ALTER TABLE user ADD COLUMN account_origin VARCHAR(32) DEFAULT 'local' NOT NULL");
        }
        $workspace = $schema->getTable('workspace');
        if (!$workspace->hasColumn('authz_version')) {
            $this->addSql('ALTER TABLE workspace ADD COLUMN authz_version INTEGER DEFAULT 1 NOT NULL');
        }
        $oauth = $schema->getTable('oauth_transaction');
        if (!$oauth->hasColumn('expected_workspace_id')) {
            $this->addSql('ALTER TABLE oauth_transaction ADD COLUMN expected_workspace_id BLOB DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_OAUTH_EXPECTED_WORKSPACE ON oauth_transaction (expected_workspace_id)');
        }
        if (!$oauth->hasColumn('expected_tenant_id')) {
            $this->addSql('ALTER TABLE oauth_transaction ADD COLUMN expected_tenant_id VARCHAR(36) DEFAULT NULL');
        }

        if (!$schema->hasTable('microsoft_tenant_connection')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_tenant_connection (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    tenant_id VARCHAR(36) NOT NULL,
    issuer VARCHAR(255) NOT NULL,
    state VARCHAR(16) NOT NULL,
    authz_version INTEGER DEFAULT 1 NOT NULL,
    consent_version INTEGER DEFAULT 1 NOT NULL,
    configuration_version INTEGER DEFAULT 1 NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_TENANT_WORKSPACE ON microsoft_tenant_connection (workspace_id, tenant_id)');
            $this->addSql('CREATE INDEX IDX_MS_TENANT_WORKSPACE ON microsoft_tenant_connection (workspace_id)');
        }

        if (!$schema->hasTable('microsoft_workspace_identity')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_workspace_identity (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    tenant_connection_id BLOB NOT NULL,
    user_id BLOB NOT NULL,
    object_id VARCHAR(36) NOT NULL,
    state VARCHAR(16) NOT NULL,
    authz_version INTEGER DEFAULT 1 NOT NULL,
    display_name VARCHAR(255) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_IDENTITY_CONNECTION_OBJECT ON microsoft_workspace_identity (tenant_connection_id, object_id)');
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_IDENTITY_WORKSPACE_USER ON microsoft_workspace_identity (workspace_id, user_id)');
            $this->addSql('CREATE INDEX IDX_MS_IDENTITY_USER ON microsoft_workspace_identity (user_id)');
        }

        if (!$schema->hasTable('workspace_membership')) {
            $this->addSql(<<<'SQL'
CREATE TABLE workspace_membership (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    user_id BLOB NOT NULL,
    tenant_connection_id BLOB DEFAULT NULL,
    role VARCHAR(16) NOT NULL,
    origin VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL,
    authz_version INTEGER DEFAULT 1 NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
    FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_WORKSPACE_MEMBERSHIP_USER ON workspace_membership (workspace_id, user_id)');
            $this->addSql('CREATE INDEX IDX_WORKSPACE_MEMBERSHIP_USER ON workspace_membership (user_id)');
            $this->addSql('CREATE INDEX IDX_WORKSPACE_MEMBERSHIP_CONNECTION ON workspace_membership (tenant_connection_id)');
            $this->addSql("INSERT INTO workspace_membership SELECT randomblob(16), id, owner_id, NULL, 'manager', 'local', 'active', 1, datetime('now'), datetime('now') FROM workspace WHERE owner_id IS NOT NULL");
            $this->addSql("INSERT OR IGNORE INTO workspace_membership SELECT randomblob(16), workspace_id, user_id, NULL, 'viewer', 'local', 'active', 1, datetime('now'), datetime('now') FROM workspace_user");
        }

        if (!$schema->hasTable('microsoft_group_role_binding')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_group_role_binding (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    tenant_connection_id BLOB NOT NULL,
    group_object_id VARCHAR(36) NOT NULL,
    role VARCHAR(16) NOT NULL,
    created_at DATETIME NOT NULL,
    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_GROUP_WORKSPACE_OBJECT ON microsoft_group_role_binding (workspace_id, group_object_id)');
            $this->addSql('CREATE INDEX IDX_MS_GROUP_CONNECTION ON microsoft_group_role_binding (tenant_connection_id)');
        }

        if (!$schema->hasTable('microsoft_enterprise_onboarding')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_enterprise_onboarding (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    started_by_id BLOB NOT NULL,
    expected_tenant_id VARCHAR(36) NOT NULL,
    verified_admin_object_id VARCHAR(36) DEFAULT NULL,
    channel VARCHAR(16) NOT NULL,
    state VARCHAR(16) NOT NULL,
    lock_version INTEGER DEFAULT 1 NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    FOREIGN KEY (started_by_id) REFERENCES user (id)
)
SQL);
            $this->addSql('CREATE UNIQUE INDEX UNIQ_MS_ONBOARDING_WORKSPACE_TENANT ON microsoft_enterprise_onboarding (workspace_id, expected_tenant_id)');
            $this->addSql('CREATE INDEX IDX_MS_ONBOARDING_STARTED_BY ON microsoft_enterprise_onboarding (started_by_id)');
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['microsoft_group_role_binding', 'workspace_membership', 'microsoft_workspace_identity', 'microsoft_enterprise_onboarding', 'microsoft_tenant_connection'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
    }

    private function makeUserEmailNullable(Schema $schema): void
    {
        $email = $schema->getTable('user')->getColumn('email');
        if (!$email->getNotnull()) {
            return;
        }

        $create = $this->connection->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'user'");
        if (!is_string($create)) {
            throw new RuntimeException('Unable to inspect the SQLite user table.');
        }
        $temporary = preg_replace('/^CREATE TABLE\s+[\"`]?user[\"`]?\s*\(/i', 'CREATE TABLE user_microsoft_upgrade (', $create, 1, $tableCount);
        $temporary = is_string($temporary)
            ? preg_replace('/(\bemail\b\s+VARCHAR\(\d+\))\s+NOT NULL/i', '$1 DEFAULT NULL', $temporary, 1, $emailCount)
            : null;
        if (!is_string($temporary) || $tableCount !== 1 || $emailCount !== 1) {
            throw new RuntimeException('Unable to make the SQLite user email nullable safely.');
        }

        $indexes = $this->connection->fetchFirstColumn("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'user' AND sql IS NOT NULL");
        $columns = array_keys($this->connection->createSchemaManager()->listTableColumns('user'));
        $quoted = implode(', ', array_map(static fn(string $column): string => '"' . str_replace('"', '""', $column) . '"', $columns));

        $this->connection->executeStatement('PRAGMA foreign_keys = OFF');
        $this->connection->executeStatement($temporary);
        $this->connection->executeStatement("INSERT INTO user_microsoft_upgrade ($quoted) SELECT $quoted FROM user");
        $this->connection->executeStatement('DROP TABLE user');
        $this->connection->executeStatement('ALTER TABLE user_microsoft_upgrade RENAME TO user');
        foreach ($indexes as $indexSql) {
            if (is_string($indexSql) && trim($indexSql) !== '') {
                $this->connection->executeStatement($indexSql);
            }
        }
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
    }
}
