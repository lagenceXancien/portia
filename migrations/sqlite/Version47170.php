<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Portia on the computer, PR 8 lot 5b (14/12): a write or a command parks the Chat's turn instead of holding the
 * request. The action knows the message and the call it answers, so the turn resumes on the computer's result read
 * from here, and when the computer took it, so an action nobody finished can expire.
 */
final class Version47170 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Companion actions: the message and call they answer, and when the computer took them.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('companion_action')) {
            return;
        }
        $table = $schema->getTable('companion_action');
        if (!$table->hasColumn('message_id')) {
            $this->addSql('ALTER TABLE companion_action ADD COLUMN message_id VARCHAR(36) DEFAULT NULL');
        }
        if (!$table->hasColumn('call_id')) {
            $this->addSql('ALTER TABLE companion_action ADD COLUMN call_id VARCHAR(100) DEFAULT NULL');
        }
        if (!$table->hasColumn('claimed_at')) {
            $this->addSql('ALTER TABLE companion_action ADD COLUMN claimed_at DATETIME DEFAULT NULL');
        }
        if (!$table->hasIndex('IDX_COMPANION_ACTION_MESSAGE')) {
            $this->addSql('CREATE INDEX IDX_COMPANION_ACTION_MESSAGE ON companion_action (message_id)');
        }
        if (!$table->hasIndex('IDX_COMPANION_ACTION_STALE')) {
            $this->addSql('CREATE INDEX IDX_COMPANION_ACTION_STALE ON companion_action (status, created_at)');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
