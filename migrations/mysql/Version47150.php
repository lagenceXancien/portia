<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                . "conversation_id BINARY(16) NOT NULL, "
                . "workspace_id BINARY(16) NOT NULL, "
                . "user_id BINARY(16) NOT NULL, "
                . "last_message_id BINARY(16) NOT NULL, "
                . "summary_text LONGTEXT NOT NULL, "
                . "keywords TEXT DEFAULT NULL, "
                . "memory_consolidated_at DATETIME DEFAULT NULL, "
                . "updated_at DATETIME NOT NULL, "
                . "PRIMARY KEY(conversation_id), "
                . "INDEX IDX_CONV_SUMMARY_SCOPE(workspace_id, user_id, updated_at), "
                . "CONSTRAINT FK_CONV_SUMMARY_CONVERSATION FOREIGN KEY(conversation_id) "
                . "REFERENCES library_item(id) ON DELETE CASCADE"
                . ") DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB"
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('conversation_summary')) {
            $this->addSql('DROP TABLE conversation_summary');
        }
        if ($schema->hasTable('library_item')) {
            $table = $schema->getTable('library_item');
            if ($table->hasIndex('IDX_LIBRARY_ITEM_MEMORY_VALID_UNTIL')) {
                $this->addSql('DROP INDEX IDX_LIBRARY_ITEM_MEMORY_VALID_UNTIL ON library_item');
            }
            if ($table->hasIndex('IDX_LIBRARY_ITEM_MEMORY_KIND')) {
                $this->addSql('DROP INDEX IDX_LIBRARY_ITEM_MEMORY_KIND ON library_item');
            }
            if ($table->hasColumn('memory_valid_until')) {
                $this->addSql('ALTER TABLE library_item DROP memory_valid_until');
            }
            if ($table->hasColumn('memory_kind')) {
                $this->addSql('ALTER TABLE library_item DROP memory_kind');
            }
        }
    }
}
