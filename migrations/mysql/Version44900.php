<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds Gate 1 Microsoft Entra identities, workspace memberships, onboarding and OAuth bindings.';
    }

    public function up(Schema $schema): void
    {
        $user = $schema->getTable('user');
        if (!$user->hasColumn('account_origin')) {
            $this->addSql("ALTER TABLE `user` ADD account_origin VARCHAR(32) DEFAULT 'local' NOT NULL");
        }
        $this->addSql('ALTER TABLE `user` MODIFY email VARCHAR(255) DEFAULT NULL');

        $workspace = $schema->getTable('workspace');
        if (!$workspace->hasColumn('authz_version')) {
            $this->addSql('ALTER TABLE workspace ADD authz_version INT DEFAULT 1 NOT NULL');
        }

        $oauth = $schema->getTable('oauth_transaction');
        if (!$oauth->hasColumn('expected_workspace_id')) {
            $this->addSql('ALTER TABLE oauth_transaction ADD expected_workspace_id BINARY(16) DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_OAUTH_EXPECTED_WORKSPACE ON oauth_transaction (expected_workspace_id)');
        }
        if (!$oauth->hasColumn('expected_tenant_id')) {
            $this->addSql('ALTER TABLE oauth_transaction ADD expected_tenant_id VARCHAR(36) DEFAULT NULL');
        }
        $this->addSql('ALTER TABLE oauth_transaction MODIFY intent VARCHAR(32) NOT NULL');

        if (!$schema->hasTable('microsoft_tenant_connection')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_tenant_connection (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    tenant_id VARCHAR(36) NOT NULL,
    issuer VARCHAR(255) NOT NULL,
    state VARCHAR(16) NOT NULL,
    authz_version INT DEFAULT 1 NOT NULL,
    consent_version INT DEFAULT 1 NOT NULL,
    configuration_version INT DEFAULT 1 NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_MS_TENANT_WORKSPACE (workspace_id, tenant_id),
    INDEX IDX_MS_TENANT_WORKSPACE (workspace_id),
    CONSTRAINT FK_MS_TENANT_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('microsoft_workspace_identity')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_workspace_identity (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    tenant_connection_id BINARY(16) NOT NULL,
    user_id BINARY(16) NOT NULL,
    object_id VARCHAR(36) COLLATE utf8mb4_bin NOT NULL,
    state VARCHAR(16) NOT NULL,
    authz_version INT DEFAULT 1 NOT NULL,
    display_name VARCHAR(255) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_MS_IDENTITY_CONNECTION_OBJECT (tenant_connection_id, object_id),
    UNIQUE INDEX UNIQ_MS_IDENTITY_WORKSPACE_USER (workspace_id, user_id),
    INDEX IDX_MS_IDENTITY_USER (user_id),
    CONSTRAINT FK_MS_IDENTITY_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_IDENTITY_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_IDENTITY_USER FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('workspace_membership')) {
            $this->addSql(<<<'SQL'
CREATE TABLE workspace_membership (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    user_id BINARY(16) NOT NULL,
    tenant_connection_id BINARY(16) DEFAULT NULL,
    role VARCHAR(16) NOT NULL,
    origin VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL,
    authz_version INT DEFAULT 1 NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_WORKSPACE_MEMBERSHIP_USER (workspace_id, user_id),
    INDEX IDX_WORKSPACE_MEMBERSHIP_USER (user_id),
    INDEX IDX_WORKSPACE_MEMBERSHIP_CONNECTION (tenant_connection_id),
    CONSTRAINT FK_WORKSPACE_MEMBERSHIP_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WORKSPACE_MEMBERSHIP_USER FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE,
    CONSTRAINT FK_WORKSPACE_MEMBERSHIP_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }
        // Keep the backfill outside the CREATE guard. MySQL/MariaDB DDL is not
        // transactional, so an interrupted migration may leave the table in
        // place while the migration version is still pending. INSERT IGNORE
        // and the unique workspace/user index make both statements replayable.
        $this->addSql(<<<'SQL'
INSERT IGNORE INTO workspace_membership (id, workspace_id, user_id, tenant_connection_id, role, origin, status, authz_version, created_at, updated_at)
SELECT UNHEX(REPLACE(UUID(), '-', '')), w.id, w.owner_id, NULL, 'manager', 'local', 'active', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()
FROM workspace w WHERE w.owner_id IS NOT NULL
SQL);
        $this->addSql(<<<'SQL'
INSERT IGNORE INTO workspace_membership (id, workspace_id, user_id, tenant_connection_id, role, origin, status, authz_version, created_at, updated_at)
SELECT UNHEX(REPLACE(UUID(), '-', '')), wu.workspace_id, wu.user_id, NULL, 'viewer', 'local', 'active', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()
FROM workspace_user wu
SQL);

        if (!$schema->hasTable('microsoft_group_role_binding')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_group_role_binding (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    tenant_connection_id BINARY(16) NOT NULL,
    group_object_id VARCHAR(36) COLLATE utf8mb4_bin NOT NULL,
    role VARCHAR(16) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_MS_GROUP_WORKSPACE_OBJECT (workspace_id, group_object_id),
    INDEX IDX_MS_GROUP_CONNECTION (tenant_connection_id),
    CONSTRAINT FK_MS_GROUP_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_GROUP_CONNECTION FOREIGN KEY (tenant_connection_id) REFERENCES microsoft_tenant_connection (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('microsoft_enterprise_onboarding')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_enterprise_onboarding (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    started_by_id BINARY(16) NOT NULL,
    expected_tenant_id VARCHAR(36) NOT NULL,
    verified_admin_object_id VARCHAR(36) DEFAULT NULL,
    channel VARCHAR(16) NOT NULL,
    state VARCHAR(16) NOT NULL,
    lock_version INT DEFAULT 1 NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_MS_ONBOARDING_WORKSPACE_TENANT (workspace_id, expected_tenant_id),
    INDEX IDX_MS_ONBOARDING_STARTED_BY (started_by_id),
    CONSTRAINT FK_MS_ONBOARDING_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_MS_ONBOARDING_STARTED_BY FOREIGN KEY (started_by_id) REFERENCES `user` (id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['microsoft_group_role_binding', 'workspace_membership', 'microsoft_workspace_identity', 'microsoft_enterprise_onboarding', 'microsoft_tenant_connection'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
        // Email remains nullable: making it NOT NULL again would be destructive
        // once managed accounts exist.
    }
}
