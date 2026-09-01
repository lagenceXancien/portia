<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add progression learning activities, attempts, memory cards, and mastery snapshots';
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if (!$schema->hasTable('learning_activities')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_activities (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    goal_id BLOB NOT NULL,
                    session_id BLOB NOT NULL,
                    type VARCHAR(64) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    instruction CLOB NOT NULL,
                    interaction_mode VARCHAR(64) NOT NULL,
                    payload_json CLOB DEFAULT NULL,
                    hidden_rubric_json CLOB DEFAULT NULL,
                    position INTEGER DEFAULT 0 NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE,
                    FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_LEARNING_ACTIVITIES_WORKSPACE_USER_GOAL ON learning_activities (workspace_id, user_id, goal_id)');
            $this->addSql('CREATE INDEX IDX_LEARNING_ACTIVITIES_SESSION_POSITION ON learning_activities (session_id, position)');
            $this->addSql('CREATE INDEX IDX_LEARNING_ACTIVITIES_GOAL_TYPE ON learning_activities (goal_id, type)');
            $this->addSql('CREATE INDEX IDX_LEARNING_ACTIVITIES_GOAL_STATUS ON learning_activities (goal_id, status)');
        }

        if (!$schema->hasTable('learning_activity_attempts')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_activity_attempts (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    goal_id BLOB NOT NULL,
                    session_id BLOB NOT NULL,
                    activity_id BLOB NOT NULL,
                    answer_text CLOB DEFAULT NULL,
                    answer_json CLOB DEFAULT NULL,
                    evaluation_json CLOB DEFAULT NULL,
                    score SMALLINT DEFAULT NULL,
                    verdict VARCHAR(32) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE,
                    FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE CASCADE,
                    FOREIGN KEY (activity_id) REFERENCES learning_activities (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_LEARNING_ATTEMPTS_WORKSPACE_USER_GOAL ON learning_activity_attempts (workspace_id, user_id, goal_id)');
            $this->addSql('CREATE INDEX IDX_LEARNING_ATTEMPTS_SESSION_CREATED ON learning_activity_attempts (session_id, created_at)');
            $this->addSql('CREATE INDEX IDX_LEARNING_ATTEMPTS_ACTIVITY_CREATED ON learning_activity_attempts (activity_id, created_at)');
        }

        if (!$schema->hasTable('learning_memory_cards')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_memory_cards (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    goal_id BLOB NOT NULL,
                    source_session_id BLOB DEFAULT NULL,
                    source_activity_id BLOB DEFAULT NULL,
                    front CLOB NOT NULL,
                    back CLOB NOT NULL,
                    context CLOB DEFAULT NULL,
                    difficulty VARCHAR(32) NOT NULL,
                    mastery_score SMALLINT DEFAULT 0 NOT NULL,
                    next_review_at DATETIME DEFAULT NULL,
                    last_reviewed_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE,
                    FOREIGN KEY (source_session_id) REFERENCES coach_sessions (id) ON DELETE SET NULL,
                    FOREIGN KEY (source_activity_id) REFERENCES learning_activities (id) ON DELETE SET NULL
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_LEARNING_MEMORY_WORKSPACE_USER_GOAL ON learning_memory_cards (workspace_id, user_id, goal_id)');
            $this->addSql('CREATE INDEX IDX_LEARNING_MEMORY_GOAL_NEXT_REVIEW ON learning_memory_cards (goal_id, next_review_at)');
            $this->addSql('CREATE INDEX IDX_LEARNING_MEMORY_SOURCE_SESSION ON learning_memory_cards (source_session_id)');
            $this->addSql('CREATE INDEX IDX_LEARNING_MEMORY_SOURCE_ACTIVITY ON learning_memory_cards (source_activity_id)');
        }

        if (!$schema->hasTable('learning_mastery_snapshots')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_mastery_snapshots (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    goal_id BLOB NOT NULL,
                    target_key VARCHAR(120) NOT NULL,
                    target_label VARCHAR(255) NOT NULL,
                    mastery_score SMALLINT DEFAULT 0 NOT NULL,
                    evidence_json CLOB DEFAULT NULL,
                    updated_at DATETIME NOT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE UNIQUE INDEX UNIQ_LEARNING_MASTERY_GOAL_TARGET ON learning_mastery_snapshots (goal_id, target_key)');
            $this->addSql('CREATE INDEX IDX_LEARNING_MASTERY_WORKSPACE_USER_GOAL ON learning_mastery_snapshots (workspace_id, user_id, goal_id)');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('learning_mastery_snapshots')) {
            $this->addSql('DROP TABLE learning_mastery_snapshots');
        }

        if ($schema->hasTable('learning_memory_cards')) {
            $this->addSql('DROP TABLE learning_memory_cards');
        }

        if ($schema->hasTable('learning_activity_attempts')) {
            $this->addSql('DROP TABLE learning_activity_attempts');
        }

        if ($schema->hasTable('learning_activities')) {
            $this->addSql('DROP TABLE learning_activities');
        }
    }
}
