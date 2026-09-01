<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
    id INTEGER NOT NULL PRIMARY KEY CHECK (id = 1),
    last_hash VARCHAR(64) NOT NULL,
    updated_at VARCHAR(27) NOT NULL
)
SQL);
        }

        $this->addSql(
            "INSERT OR IGNORE INTO security_audit_head "
            . "(id, last_hash, updated_at) VALUES "
            . "(1, '0000000000000000000000000000000000000000000000000000000000000000', "
            . "'1970-01-01T00:00:00.000000Z')"
        );

        if (!$schema->hasTable('security_audit_log')) {
            $this->addSql(<<<'SQL'
CREATE TABLE security_audit_log (
    sequence_id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_id VARCHAR(32) NOT NULL,
    occurred_at VARCHAR(27) NOT NULL,
    event_type VARCHAR(80) NOT NULL,
    outcome VARCHAR(24) NOT NULL,
    actor_type VARCHAR(32) NOT NULL,
    actor_ref VARCHAR(64) DEFAULT NULL,
    subject_type VARCHAR(64) NOT NULL,
    subject_ref VARCHAR(64) DEFAULT NULL,
    workspace_ref VARCHAR(64) DEFAULT NULL,
    metadata CLOB NOT NULL,
    build_sha VARCHAR(64) NOT NULL,
    key_version INTEGER NOT NULL,
    previous_hash VARCHAR(64) NOT NULL,
    entry_hash VARCHAR(64) NOT NULL
)
SQL);
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_SECURITY_AUDIT_EVENT '
                . 'ON security_audit_log (event_id)'
            );
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_SECURITY_AUDIT_HASH '
                . 'ON security_audit_log (entry_hash)'
            );
            $this->addSql(
                'CREATE INDEX IDX_SECURITY_AUDIT_TIME '
                . 'ON security_audit_log (occurred_at)'
            );
            $this->addSql(
                'CREATE INDEX IDX_SECURITY_AUDIT_TYPE '
                . 'ON security_audit_log (event_type, occurred_at)'
            );
            $this->addSql(
                'CREATE INDEX IDX_SECURITY_AUDIT_WORKSPACE '
                . 'ON security_audit_log (workspace_ref, occurred_at)'
            );
        }

        $this->addSql('DROP TRIGGER IF EXISTS security_audit_log_no_update');
        $this->addSql('DROP TRIGGER IF EXISTS security_audit_log_no_delete');
        $this->addSql(<<<'SQL'
CREATE TRIGGER security_audit_log_no_update
BEFORE UPDATE ON security_audit_log
BEGIN
    SELECT RAISE(ABORT, 'security audit log is append-only');
END
SQL);
        $this->addSql(<<<'SQL'
CREATE TRIGGER security_audit_log_no_delete
BEFORE DELETE ON security_audit_log
BEGIN
    SELECT RAISE(ABORT, 'security audit log is append-only');
END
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
