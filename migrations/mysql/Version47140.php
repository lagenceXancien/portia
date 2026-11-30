<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            . "id BINARY(16) NOT NULL, "
            . "conversation_id BINARY(16) NOT NULL, "
            . "up_to_message_id BINARY(16) NOT NULL, "
            . "previous_compaction_id BINARY(16) DEFAULT NULL, "
            . "trigger_type VARCHAR(16) NOT NULL, "
            . "model VARCHAR(255) DEFAULT NULL, "
            . "summary_text LONGTEXT NOT NULL, "
            . "summary_tokens INT NOT NULL, "
            . "compacted_message_count INT NOT NULL, "
            . "used_credit_count NUMERIC(23, 11) DEFAULT NULL, "
            . "created_at DATETIME NOT NULL, "
            . "PRIMARY KEY(id), "
            . "INDEX IDX_CONV_COMPACTION_LOOKUP(conversation_id, up_to_message_id, created_at), "
            . "INDEX IDX_CONV_COMPACTION_PREV(previous_compaction_id), "
            . "CONSTRAINT FK_CONV_COMPACTION_CONVERSATION FOREIGN KEY(conversation_id) "
            . "REFERENCES library_item(id) ON DELETE CASCADE, "
            . "CONSTRAINT FK_CONV_COMPACTION_MESSAGE FOREIGN KEY(up_to_message_id) "
            . "REFERENCES message(id) ON DELETE CASCADE, "
            . "CONSTRAINT FK_CONV_COMPACTION_PREV FOREIGN KEY(previous_compaction_id) "
            . "REFERENCES conversation_compaction(id) ON DELETE SET NULL"
            . ") DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB"
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('conversation_compaction')) {
            $this->addSql('DROP TABLE conversation_compaction');
        }
    }
}
