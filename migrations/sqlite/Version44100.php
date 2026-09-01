<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds durable, resumable privacy erasure jobs and legal holds.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('user')->hasColumn('erased_at')) {
            $this->addSql('ALTER TABLE user ADD COLUMN erased_at DATETIME DEFAULT NULL');
        }

        if (!$schema->hasTable('privacy_erasure_request')) {
            $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_request (
    id BLOB NOT NULL PRIMARY KEY,
    user_id BLOB DEFAULT NULL,
    subject_digest VARCHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL,
    policy_version VARCHAR(64) DEFAULT NULL,
    preview CLOB NOT NULL,
    counters CLOB NOT NULL,
    failure_code VARCHAR(64) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    lock_version INTEGER NOT NULL DEFAULT 1
)
SQL);
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_PRIVACY_ERASURE_SUBJECT '
                . 'ON privacy_erasure_request (subject_digest)'
            );
            $this->addSql(
                'CREATE INDEX IDX_PRIVACY_ERASURE_STATUS '
                . 'ON privacy_erasure_request (status, updated_at)'
            );
            $this->addSql(
                'CREATE INDEX IDX_PRIVACY_ERASURE_USER '
                . 'ON privacy_erasure_request (user_id)'
            );
        }

        if (!$schema->hasTable('privacy_erasure_outbox')) {
            $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_outbox (
    id BLOB NOT NULL PRIMARY KEY,
    request_id BLOB NOT NULL,
    step VARCHAR(64) NOT NULL,
    sequence_no INTEGER NOT NULL,
    status VARCHAR(24) NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL,
    locked_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    error_code VARCHAR(64) DEFAULT NULL,
    CONSTRAINT FK_PRIVACY_ERASURE_OUTBOX_REQUEST FOREIGN KEY (request_id)
        REFERENCES privacy_erasure_request (id) ON DELETE CASCADE
)
SQL);
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_PRIVACY_ERASURE_STEP '
                . 'ON privacy_erasure_outbox (request_id, step)'
            );
            $this->addSql(
                'CREATE INDEX IDX_PRIVACY_ERASURE_OUTBOX '
                . 'ON privacy_erasure_outbox (status, available_at, sequence_no)'
            );
        }

        if (!$schema->hasTable('privacy_erasure_asset')) {
            $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_asset (
    id BLOB NOT NULL PRIMARY KEY,
    request_id BLOB NOT NULL,
    kind VARCHAR(24) NOT NULL,
    target_id VARCHAR(36) NOT NULL,
    storage VARCHAR(255) DEFAULT NULL,
    object_key VARCHAR(255) DEFAULT NULL,
    status VARCHAR(24) NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    CONSTRAINT FK_PRIVACY_ERASURE_ASSET_REQUEST FOREIGN KEY (request_id)
        REFERENCES privacy_erasure_request (id) ON DELETE CASCADE
)
SQL);
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_PRIVACY_ERASURE_ASSET '
                . 'ON privacy_erasure_asset (request_id, kind, target_id)'
            );
            $this->addSql(
                'CREATE INDEX IDX_PRIVACY_ERASURE_ASSET_STATUS '
                . 'ON privacy_erasure_asset (request_id, kind, status)'
            );
        }

        if (!$schema->hasTable('privacy_legal_hold')) {
            $this->addSql(<<<'SQL'
CREATE TABLE privacy_legal_hold (
    id BLOB NOT NULL PRIMARY KEY,
    subject_digest VARCHAR(64) NOT NULL,
    reason_code VARCHAR(64) NOT NULL,
    policy_version VARCHAR(64) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT 1,
    decided_at DATETIME NOT NULL,
    expires_at DATETIME DEFAULT NULL,
    released_at DATETIME DEFAULT NULL
)
SQL);
            $this->addSql(
                'CREATE INDEX IDX_PRIVACY_LEGAL_HOLD_SUBJECT '
                . 'ON privacy_legal_hold (subject_digest, is_active)'
            );
        }
    }

    public function down(Schema $schema): void
    {
        foreach (
            [
                'privacy_erasure_asset',
                'privacy_erasure_outbox',
                'privacy_legal_hold',
                'privacy_erasure_request',
            ] as $table
        ) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }

        if ($schema->getTable('user')->hasColumn('erased_at')) {
            $this->addSql('ALTER TABLE user DROP COLUMN erased_at');
        }
    }
}
