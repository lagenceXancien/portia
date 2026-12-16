<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version47150 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add memory_kind and memory_valid_until on library_item, plus conversation_summary table for episodic memory.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('library_item')) {
            $table = $schema->getTable('library_item');
            if (!$table->hasColumn('memory_kind')) {
                $this->addSql('ALTER TABLE library_item ADD memory_kind VARCHAR(24) DEFAULT NULL');
            }
            if (!$table->hasColumn('memory_valid_until')) {
                $this->addSql('ALTER TABLE library_item ADD memory_valid_until DATETIME DEFAULT NULL');
            }
            if (!$table->hasIndex('IDX_LIBRARY_ITEM_MEMORY_KIND')) {
                $this->addSql('CREATE INDEX IDX_LIBRARY_ITEM_MEMORY_KIND ON library_item (memory_kind)');
            }
            if (!$table->hasIndex('IDX_LIBRARY_ITEM_MEMORY_VALID_UNTIL')) {
                $this->addSql('CREATE INDEX IDX_LIBRARY_ITEM_MEMORY_VALID_UNTIL ON library_item (memory_valid_until)');
            }
        }

        if (!$schema->hasTable('conversation_summary')) {
            $this->addSql(
                "CREATE TABLE conversation_summary ("
                . "conversation_id BLOB NOT NULL PRIMARY KEY, "
                . "workspace_id BLOB NOT NULL, "
                . "user_id BLOB NOT NULL, "
                . "last_message_id BLOB NOT NULL, "
                . "summary_text CLOB NOT NULL, "
                . "keywords CLOB DEFAULT NULL, "
                . "memory_consolidated_at DATETIME DEFAULT NULL, "
                . "updated_at DATETIME NOT NULL, "
                . "CONSTRAINT FK_CONV_SUMMARY_CONVERSATION FOREIGN KEY(conversation_id) "
                . "REFERENCES library_item(id) ON DELETE CASCADE"
                . ")"
            );
            $this->addSql(
                'CREATE INDEX IDX_CONV_SUMMARY_SCOPE '
                . 'ON conversation_summary(workspace_id, user_id, updated_at)'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('conversation_summary')) {
            $this->addSql('DROP TABLE conversation_summary');
        }
    }
}
