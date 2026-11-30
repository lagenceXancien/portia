<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version47140 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add conversation_compaction table for persistent branch-aware conversation compaction checkpoints.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('conversation_compaction')) {
            return;
        }

        $this->addSql(
            "CREATE TABLE conversation_compaction ("
            . "id BLOB NOT NULL PRIMARY KEY, "
            . "conversation_id BLOB NOT NULL, "
            . "up_to_message_id BLOB NOT NULL, "
            . "previous_compaction_id BLOB DEFAULT NULL, "
            . "trigger_type VARCHAR(16) NOT NULL, "
            . "model VARCHAR(255) DEFAULT NULL, "
            . "summary_text CLOB NOT NULL, "
            . "summary_tokens INTEGER NOT NULL, "
            . "compacted_message_count INTEGER NOT NULL, "
            . "used_credit_count NUMERIC(23, 11) DEFAULT NULL, "
            . "created_at DATETIME NOT NULL, "
            . "CONSTRAINT FK_CONV_COMPACTION_CONVERSATION FOREIGN KEY(conversation_id) "
            . "REFERENCES library_item(id) ON DELETE CASCADE, "
            . "CONSTRAINT FK_CONV_COMPACTION_MESSAGE FOREIGN KEY(up_to_message_id) "
            . "REFERENCES message(id) ON DELETE CASCADE, "
            . "CONSTRAINT FK_CONV_COMPACTION_PREV FOREIGN KEY(previous_compaction_id) "
            . "REFERENCES conversation_compaction(id) ON DELETE SET NULL"
            . ")"
        );
        $this->addSql(
            'CREATE INDEX IDX_CONV_COMPACTION_LOOKUP '
            . 'ON conversation_compaction(conversation_id, up_to_message_id, created_at)'
        );
        $this->addSql(
            'CREATE INDEX IDX_CONV_COMPACTION_PREV '
            . 'ON conversation_compaction(previous_compaction_id)'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('conversation_compaction')) {
            $this->addSql('DROP TABLE conversation_compaction');
        }
    }
}
