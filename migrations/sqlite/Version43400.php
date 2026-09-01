<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
    id BLOB NOT NULL PRIMARY KEY,
    conversation_id BLOB NOT NULL,
    active_conversation_id BLOB DEFAULT NULL,
    workspace_id BLOB NOT NULL,
    user_id BLOB NOT NULL,
    message_id BLOB DEFAULT NULL,
    idempotency_key VARCHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL,
    started_at DATETIME NOT NULL,
    heartbeat_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    finished_at DATETIME DEFAULT NULL
)
SQL);
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_CHAT_RUN_ACTIVE'
                    . ' ON conversation_generation_run (active_conversation_id)'
            );
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_CHAT_RUN_IDEMPOTENCY'
                    . ' ON conversation_generation_run (workspace_id, conversation_id, idempotency_key)'
            );
            $this->addSql(
                'CREATE INDEX IDX_CHAT_RUN_CONVERSATION'
                    . ' ON conversation_generation_run (conversation_id)'
            );
            $this->addSql(
                'CREATE INDEX IDX_CHAT_RUN_EXPIRY'
                    . ' ON conversation_generation_run (status, heartbeat_at, expires_at)'
            );
        }

        if (!$schema->hasTable('credit_reservation')) {
            $this->addSql(<<<'SQL'
CREATE TABLE credit_reservation (
    id BLOB NOT NULL PRIMARY KEY,
    workspace_id BLOB NOT NULL,
    correlation_id VARCHAR(64) NOT NULL,
    operation VARCHAR(128) NOT NULL,
    model VARCHAR(255) NOT NULL,
    estimated_credit_count NUMERIC(23, 11) NOT NULL,
    actual_credit_count NUMERIC(23, 11) DEFAULT NULL,
    status VARCHAR(16) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    settled_at DATETIME DEFAULT NULL
)
SQL);
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_CREDIT_RESERVATION_OPERATION'
                    . ' ON credit_reservation (workspace_id, correlation_id, operation)'
            );
            $this->addSql(
                'CREATE INDEX IDX_CREDIT_RESERVATION_EXPIRY'
                    . ' ON credit_reservation (status, expires_at)'
            );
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
