<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Portia on the computer, lot 1 bis (24/11): a write can be approved from the Chat, and the computer knows which
 * conversation asked, so a person can allow one conversation's commands for an hour.
 */
final class Version46970 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Companion actions: decision from the Chat and conversation id.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('companion_action')) {
            return;
        }
        $table = $schema->getTable('companion_action');
        if (!$table->hasColumn('decision')) {
            $this->addSql('ALTER TABLE companion_action ADD COLUMN decision VARCHAR(16) DEFAULT NULL');
        }
        if (!$table->hasColumn('conversation_id')) {
            $this->addSql('ALTER TABLE companion_action ADD COLUMN conversation_id VARCHAR(36) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
