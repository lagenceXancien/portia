<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rupture Coach: add generation attempts, purge non-publishable sessions, drop coach_cards';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('coach_generation_attempts')) {
            $this->addSql(
                'CREATE TABLE coach_generation_attempts (
                    id BINARY(16) NOT NULL COMMENT "(DC2Type:uuid_binary)",
                    workspace_id BINARY(16) NOT NULL COMMENT "(DC2Type:uuid_binary)",
                    user_id BINARY(16) NOT NULL COMMENT "(DC2Type:uuid_binary)",
                    goal_id BINARY(16) NOT NULL COMMENT "(DC2Type:uuid_binary)",
                    session_id BINARY(16) DEFAULT NULL COMMENT "(DC2Type:uuid_binary)",
                    trigger_name VARCHAR(32) NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    reason VARCHAR(64) DEFAULT NULL,
                    source_period_start DATETIME DEFAULT NULL,
                    source_period_end DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    started_at DATETIME NOT NULL,
                    finished_at DATETIME DEFAULT NULL,
                    INDEX IDX_COACH_GENERATION_WORKSPACE_USER_GOAL (workspace_id, user_id, goal_id),
                    INDEX IDX_COACH_GENERATION_GOAL_STATUS (goal_id, status),
                    INDEX IDX_COACH_GENERATION_GOAL_CREATED (goal_id, created_at),
                    INDEX IDX_COACH_GENERATION_SESSION (session_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
            );
            $this->addSql('ALTER TABLE coach_generation_attempts ADD CONSTRAINT FK_COACH_GENERATION_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_generation_attempts ADD CONSTRAINT FK_COACH_GENERATION_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_generation_attempts ADD CONSTRAINT FK_COACH_GENERATION_GOAL FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_generation_attempts ADD CONSTRAINT FK_COACH_GENERATION_SESSION FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE SET NULL');
        }

        $invalid = "session_type <> 'learning_session.v2'
            OR JSON_UNQUOTE(JSON_EXTRACT(content, '$.content_source')) IS NULL
            OR JSON_UNQUOTE(JSON_EXTRACT(content, '$.content_source')) <> 'ai'
            OR JSON_UNQUOTE(JSON_EXTRACT(content, '$.quality_status')) IS NULL
            OR JSON_UNQUOTE(JSON_EXTRACT(content, '$.quality_status')) <> 'ai_validated'";

        $this->addSql("DELETE FROM learning_activity_attempts WHERE activity_id IN (SELECT id FROM learning_activities WHERE session_id IN (SELECT id FROM coach_sessions WHERE {$invalid}))");
        $this->addSql("DELETE FROM learning_activities WHERE session_id IN (SELECT id FROM coach_sessions WHERE {$invalid})");
        $this->addSql("DELETE FROM learning_memory_cards WHERE source_session_id IN (SELECT id FROM coach_sessions WHERE {$invalid})");
        $this->addSql("DELETE FROM coach_session_feedback WHERE session_id IN (SELECT id FROM coach_sessions WHERE {$invalid})");
        $this->addSql("DELETE FROM coach_sessions WHERE {$invalid}");

        if ($schema->hasTable('coach_cards')) {
            $this->addSql('DROP TABLE coach_cards');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('coach_generation_attempts')) {
            $this->addSql('DROP TABLE coach_generation_attempts');
        }
    }
}
