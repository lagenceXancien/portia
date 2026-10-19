<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Backfills unambiguous Microsoft login identities without email-based account merging.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('microsoft_identity_migration_issue')) {
            $this->addSql(<<<'SQL'
CREATE TABLE microsoft_identity_migration_issue (
    identity_id BINARY(16) NOT NULL,
    reason VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (identity_id),
    CONSTRAINT FK_MS_IDENTITY_MIGRATION_ISSUE FOREIGN KEY (identity_id) REFERENCES microsoft_workspace_identity (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        $subject = "LOWER(CONCAT(c.tenant_id, ':', i.object_id))";
        $this->addSql("INSERT IGNORE INTO microsoft_identity_migration_issue (identity_id, reason, created_at) SELECT i.id, 'missing_email', UTC_TIMESTAMP() FROM microsoft_workspace_identity i JOIN `user` u ON u.id = i.user_id WHERE u.email IS NULL OR TRIM(u.email) = ''");
        $this->addSql("INSERT IGNORE INTO microsoft_identity_migration_issue (identity_id, reason, created_at) SELECT i.id, 'subject_conflict', UTC_TIMESTAMP() FROM microsoft_workspace_identity i JOIN microsoft_tenant_connection c ON c.id = i.tenant_connection_id WHERE EXISTS (SELECT 1 FROM federated_identity f WHERE f.provider = 'microsoft' AND f.subject = $subject AND f.user_id <> i.user_id)");
        $this->addSql("INSERT IGNORE INTO microsoft_identity_migration_issue (identity_id, reason, created_at) SELECT i.id, 'user_conflict', UTC_TIMESTAMP() FROM microsoft_workspace_identity i JOIN microsoft_tenant_connection c ON c.id = i.tenant_connection_id WHERE EXISTS (SELECT 1 FROM federated_identity f WHERE f.provider = 'microsoft' AND f.user_id = i.user_id AND f.subject <> $subject)");
        $this->addSql("INSERT IGNORE INTO microsoft_identity_migration_issue (identity_id, reason, created_at) SELECT i.id, 'ambiguous_identity', UTC_TIMESTAMP() FROM microsoft_workspace_identity i JOIN microsoft_tenant_connection c ON c.id = i.tenant_connection_id WHERE EXISTS (SELECT 1 FROM microsoft_workspace_identity i2 JOIN microsoft_tenant_connection c2 ON c2.id = i2.tenant_connection_id WHERE c2.tenant_id = c.tenant_id AND i2.object_id = i.object_id AND i2.user_id <> i.user_id)");

        $this->addSql(<<<'SQL'
INSERT IGNORE INTO federated_identity (provider, subject, user_id, email_at_link, created_at, updated_at)
SELECT 'microsoft', LOWER(CONCAT(c.tenant_id, ':', i.object_id)), i.user_id, u.email, UTC_TIMESTAMP(), UTC_TIMESTAMP()
FROM microsoft_workspace_identity i
JOIN microsoft_tenant_connection c ON c.id = i.tenant_connection_id
JOIN `user` u ON u.id = i.user_id
LEFT JOIN microsoft_identity_migration_issue issue ON issue.identity_id = i.id
WHERE issue.identity_id IS NULL AND u.email IS NOT NULL AND TRIM(u.email) <> ''
SQL);
    }

    public function down(Schema $schema): void
    {
        // Federated identities may have become active login methods after the
        // migration and are intentionally retained on rollback.
        if ($schema->hasTable('microsoft_identity_migration_issue')) {
            $this->addSql('DROP TABLE microsoft_identity_migration_issue');
        }
    }
}
