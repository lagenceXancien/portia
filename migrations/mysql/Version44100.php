<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            $this->addSql('ALTER TABLE `user` ADD erased_at DATETIME DEFAULT NULL');
        }

        if (!$schema->hasTable('privacy_erasure_request')) {
            $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_request (
    id BINARY(16) NOT NULL,
    user_id BINARY(16) DEFAULT NULL,
    subject_digest VARCHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL,
    policy_version VARCHAR(64) DEFAULT NULL,
    preview JSON NOT NULL,
    counters JSON NOT NULL,
    failure_code VARCHAR(64) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    lock_version INT NOT NULL DEFAULT 1,
    UNIQUE INDEX UNIQ_PRIVACY_ERASURE_SUBJECT (subject_digest),
    INDEX IDX_PRIVACY_ERASURE_STATUS (status, updated_at),
    INDEX IDX_PRIVACY_ERASURE_USER (user_id),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('privacy_erasure_outbox')) {
            $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_outbox (
    id BINARY(16) NOT NULL,
    request_id BINARY(16) NOT NULL,
    step VARCHAR(64) NOT NULL,
    sequence_no INT NOT NULL,
    status VARCHAR(24) NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL,
    locked_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    error_code VARCHAR(64) DEFAULT NULL,
    UNIQUE INDEX UNIQ_PRIVACY_ERASURE_STEP (request_id, step),
    INDEX IDX_PRIVACY_ERASURE_OUTBOX (status, available_at, sequence_no),
    PRIMARY KEY(id),
    CONSTRAINT FK_PRIVACY_ERASURE_OUTBOX_REQUEST FOREIGN KEY (request_id)
        REFERENCES privacy_erasure_request (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('privacy_erasure_asset')) {
            $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_asset (
    id BINARY(16) NOT NULL,
    request_id BINARY(16) NOT NULL,
    kind VARCHAR(24) NOT NULL,
    target_id VARCHAR(36) NOT NULL,
    storage VARCHAR(255) DEFAULT NULL,
    object_key VARCHAR(255) DEFAULT NULL,
    status VARCHAR(24) NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    UNIQUE INDEX UNIQ_PRIVACY_ERASURE_ASSET (request_id, kind, target_id),
    INDEX IDX_PRIVACY_ERASURE_ASSET_STATUS (request_id, kind, status),
    PRIMARY KEY(id),
    CONSTRAINT FK_PRIVACY_ERASURE_ASSET_REQUEST FOREIGN KEY (request_id)
        REFERENCES privacy_erasure_request (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('privacy_legal_hold')) {
            $this->addSql(<<<'SQL'
CREATE TABLE privacy_legal_hold (
    id BINARY(16) NOT NULL,
    subject_digest VARCHAR(64) NOT NULL,
    reason_code VARCHAR(64) NOT NULL,
    policy_version VARCHAR(64) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    decided_at DATETIME NOT NULL,
    expires_at DATETIME DEFAULT NULL,
    released_at DATETIME DEFAULT NULL,
    INDEX IDX_PRIVACY_LEGAL_HOLD_SUBJECT (subject_digest, is_active),
    PRIMARY KEY(id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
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
            $this->addSql('ALTER TABLE `user` DROP erased_at');
        }
    }
}
