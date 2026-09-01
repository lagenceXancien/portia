<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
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
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if (!$schema->hasTable('coach_generation_attempts')) {
            $this->addSql(
                'CREATE TABLE coach_generation_attempts (
                    id BLOB NOT NULL,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    goal_id BLOB NOT NULL,
                    session_id BLOB DEFAULT NULL,
                    trigger_name VARCHAR(32) NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    reason VARCHAR(64) DEFAULT NULL,
                    source_period_start DATETIME DEFAULT NULL,
                    source_period_end DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    started_at DATETIME NOT NULL,
                    finished_at DATETIME DEFAULT NULL,
                    PRIMARY KEY(id),
                    FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE,
                    FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE,
                    FOREIGN KEY(goal_id) REFERENCES learning_goals(id) ON DELETE CASCADE,
                    FOREIGN KEY(session_id) REFERENCES coach_sessions(id) ON DELETE SET NULL
                )'
            );
            $this->addSql('CREATE INDEX IDX_COACH_GENERATION_WORKSPACE_USER_GOAL ON coach_generation_attempts (workspace_id, user_id, goal_id)');
            $this->addSql('CREATE INDEX IDX_COACH_GENERATION_GOAL_STATUS ON coach_generation_attempts (goal_id, status)');
            $this->addSql('CREATE INDEX IDX_COACH_GENERATION_GOAL_CREATED ON coach_generation_attempts (goal_id, created_at)');
        }

        $invalid = "session_type <> 'learning_session.v2'
            OR json_extract(content, '$.content_source') IS NULL
            OR json_extract(content, '$.content_source') <> 'ai'
            OR json_extract(content, '$.quality_status') IS NULL
            OR json_extract(content, '$.quality_status') <> 'ai_validated'";

        $this->addSql("DELETE FROM learning_activity_attempts WHERE activity_id IN (SELECT id FROM learning_activities WHERE session_id IN (SELECT id FROM coach_sessions WHERE {$invalid}))");
        $this->addSql("DELETE FROM learning_activities WHERE session_id IN (SELECT id FROM coach_sessions WHERE {$invalid})");
        $this->addSql("DELETE FROM learning_memory_cards WHERE source_session_id IN (SELECT id FROM coach_sessions WHERE {$invalid})");
        $this->addSql("DELETE FROM coach_session_feedback WHERE session_id IN (SELECT id FROM coach_sessions WHERE {$invalid})");
        $this->addSql("DELETE FROM coach_sessions WHERE {$invalid}");

        if ($schema->hasTable('coach_cards')) {
            $schema->dropTable('coach_cards');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('coach_generation_attempts')) {
            $this->addSql('DROP TABLE coach_generation_attempts');
        }
    }
}
