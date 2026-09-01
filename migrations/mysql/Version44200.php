<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds an HMAC chained, append-only security audit ledger.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('security_audit_head')) {
            $this->addSql(<<<'SQL'
CREATE TABLE security_audit_head (
    id TINYINT UNSIGNED NOT NULL,
    last_hash CHAR(64) NOT NULL,
    updated_at VARCHAR(27) NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT CHK_SECURITY_AUDIT_HEAD_ID CHECK (id = 1)
) DEFAULT CHARACTER SET ascii COLLATE `ascii_bin` ENGINE = InnoDB
SQL);
        }

        $this->addSql(
            "INSERT IGNORE INTO security_audit_head (id, last_hash, updated_at) "
            . "VALUES (1, REPEAT('0', 64), '1970-01-01T00:00:00.000000Z')"
        );

        if (!$schema->hasTable('security_audit_log')) {
            $this->addSql(<<<'SQL'
CREATE TABLE security_audit_log (
    sequence_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id CHAR(32) NOT NULL,
    occurred_at VARCHAR(27) NOT NULL,
    event_type VARCHAR(80) NOT NULL,
    outcome VARCHAR(24) NOT NULL,
    actor_type VARCHAR(32) NOT NULL,
    actor_ref CHAR(64) DEFAULT NULL,
    subject_type VARCHAR(64) NOT NULL,
    subject_ref CHAR(64) DEFAULT NULL,
    workspace_ref CHAR(64) DEFAULT NULL,
    metadata JSON NOT NULL,
    build_sha VARCHAR(64) NOT NULL,
    key_version INT UNSIGNED NOT NULL,
    previous_hash CHAR(64) NOT NULL,
    entry_hash CHAR(64) NOT NULL,
    UNIQUE INDEX UNIQ_SECURITY_AUDIT_EVENT (event_id),
    UNIQUE INDEX UNIQ_SECURITY_AUDIT_HASH (entry_hash),
    INDEX IDX_SECURITY_AUDIT_TIME (occurred_at),
    INDEX IDX_SECURITY_AUDIT_TYPE (event_type, occurred_at),
    INDEX IDX_SECURITY_AUDIT_WORKSPACE (workspace_ref, occurred_at),
    PRIMARY KEY (sequence_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_bin` ENGINE = InnoDB
SQL);
        }

        $this->addSql('DROP TRIGGER IF EXISTS security_audit_log_no_update');
        $this->addSql('DROP TRIGGER IF EXISTS security_audit_log_no_delete');
        $this->addSql(<<<'SQL'
CREATE TRIGGER security_audit_log_no_update
BEFORE UPDATE ON security_audit_log
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'security audit log is append-only'
SQL);
        $this->addSql(<<<'SQL'
CREATE TRIGGER security_audit_log_no_delete
BEFORE DELETE ON security_audit_log
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'security audit log is append-only'
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER IF EXISTS security_audit_log_no_update');
        $this->addSql('DROP TRIGGER IF EXISTS security_audit_log_no_delete');

        if ($schema->hasTable('security_audit_log')) {
            $this->addSql('DROP TABLE security_audit_log');
        }

        if ($schema->hasTable('security_audit_head')) {
            $this->addSql('DROP TABLE security_audit_head');
        }
    }
}
