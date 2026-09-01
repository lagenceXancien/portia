<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds durable chat generation runs and atomic credit reservation ledger.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('conversation_generation_run')) {
            $this->addSql(<<<'SQL'
CREATE TABLE conversation_generation_run (
    id BINARY(16) NOT NULL,
    conversation_id BINARY(16) NOT NULL,
    active_conversation_id BINARY(16) DEFAULT NULL,
    workspace_id BINARY(16) NOT NULL,
    user_id BINARY(16) NOT NULL,
    message_id BINARY(16) DEFAULT NULL,
    idempotency_key VARCHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL,
    started_at DATETIME NOT NULL,
    heartbeat_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    finished_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_CHAT_RUN_ACTIVE (active_conversation_id),
    UNIQUE INDEX UNIQ_CHAT_RUN_IDEMPOTENCY (workspace_id, conversation_id, idempotency_key),
    INDEX IDX_CHAT_RUN_CONVERSATION (conversation_id),
    INDEX IDX_CHAT_RUN_EXPIRY (status, heartbeat_at, expires_at)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }

        if (!$schema->hasTable('credit_reservation')) {
            $this->addSql(<<<'SQL'
CREATE TABLE credit_reservation (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    correlation_id VARCHAR(64) NOT NULL,
    operation VARCHAR(128) NOT NULL,
    model VARCHAR(255) NOT NULL,
    estimated_credit_count NUMERIC(23, 11) NOT NULL,
    actual_credit_count NUMERIC(23, 11) DEFAULT NULL,
    status VARCHAR(16) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    settled_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE INDEX UNIQ_CREDIT_RESERVATION_OPERATION (workspace_id, correlation_id, operation),
    INDEX IDX_CREDIT_RESERVATION_EXPIRY (status, expires_at)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('credit_reservation')) {
            $this->addSql('DROP TABLE credit_reservation');
        }
        if ($schema->hasTable('conversation_generation_run')) {
            $this->addSql('DROP TABLE conversation_generation_run');
        }
    }
}
