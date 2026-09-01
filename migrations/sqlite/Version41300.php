<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add progression goals and isolated coaching sessions';
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if (!$schema->hasTable('learning_goals')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_goals (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    goal_type VARCHAR(64) NOT NULL,
                    coach_type VARCHAR(64) NOT NULL,
                    job_title VARCHAR(255) DEFAULT NULL,
                    responsibilities CLOB DEFAULT NULL,
                    current_level VARCHAR(120) DEFAULT NULL,
                    desired_outcome CLOB DEFAULT NULL,
                    frequency VARCHAR(32) NOT NULL,
                    schedule_time VARCHAR(8) DEFAULT NULL,
                    schedule_days CLOB DEFAULT NULL,
                    intensity VARCHAR(32) NOT NULL,
                    allowed_source_types CLOB DEFAULT NULL,
                    excluded_project_ids CLOB DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_LEARNING_GOALS_WORKSPACE_USER_STATUS ON learning_goals (workspace_id, user_id, status)');
            $this->addSql('CREATE INDEX IDX_LEARNING_GOALS_WORKSPACE_TYPE ON learning_goals (workspace_id, goal_type)');
            $this->addSql('CREATE INDEX IDX_LEARNING_GOALS_USER_STATUS ON learning_goals (user_id, status)');
        }

        if (!$schema->hasTable('coach_sessions')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE coach_sessions (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    goal_id BLOB NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    coach_type VARCHAR(64) NOT NULL,
                    session_type VARCHAR(64) NOT NULL,
                    source_period_start DATETIME DEFAULT NULL,
                    source_period_end DATETIME DEFAULT NULL,
                    content CLOB DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    relevance_score SMALLINT DEFAULT NULL,
                    generated_at DATETIME NOT NULL,
                    started_at DATETIME DEFAULT NULL,
                    completed_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_COACH_SESSIONS_WORKSPACE_USER_GOAL ON coach_sessions (workspace_id, user_id, goal_id)');
            $this->addSql('CREATE INDEX IDX_COACH_SESSIONS_GOAL_STATUS ON coach_sessions (goal_id, status)');
            $this->addSql('CREATE INDEX IDX_COACH_SESSIONS_GOAL_GENERATED ON coach_sessions (goal_id, generated_at)');
        }

        if (!$schema->hasTable('coach_cards')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE coach_cards (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    goal_id BLOB NOT NULL,
                    session_id BLOB NOT NULL,
                    type VARCHAR(32) NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    prompt CLOB NOT NULL,
                    expected_answer CLOB DEFAULT NULL,
                    user_answer CLOB DEFAULT NULL,
                    correction CLOB DEFAULT NULL,
                    metadata CLOB DEFAULT NULL,
                    position INTEGER DEFAULT 0 NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE,
                    FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_COACH_CARDS_WORKSPACE_USER_GOAL ON coach_cards (workspace_id, user_id, goal_id)');
            $this->addSql('CREATE INDEX IDX_COACH_CARDS_SESSION_POSITION ON coach_cards (session_id, position)');
            $this->addSql('CREATE INDEX IDX_COACH_CARDS_GOAL_TYPE ON coach_cards (goal_id, type)');
        }

        if (!$schema->hasTable('activity_learning_sources')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE activity_learning_sources (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    source_type VARCHAR(64) NOT NULL,
                    source_id VARCHAR(64) DEFAULT NULL,
                    source_title VARCHAR(255) DEFAULT NULL,
                    source_text CLOB NOT NULL,
                    sensitivity_level VARCHAR(32) NOT NULL,
                    metadata CLOB DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_ACTIVITY_LEARNING_SOURCES_WORKSPACE_USER_TYPE ON activity_learning_sources (workspace_id, user_id, source_type)');
            $this->addSql('CREATE INDEX IDX_ACTIVITY_LEARNING_SOURCES_WORKSPACE_USER_CREATED ON activity_learning_sources (workspace_id, user_id, created_at)');
            $this->addSql('CREATE INDEX IDX_ACTIVITY_LEARNING_SOURCES_SOURCE ON activity_learning_sources (source_type, source_id)');
        }

        if (!$schema->hasTable('coach_session_feedback')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE coach_session_feedback (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    goal_id BLOB NOT NULL,
                    session_id BLOB NOT NULL,
                    rating VARCHAR(32) NOT NULL,
                    difficulty VARCHAR(32) DEFAULT NULL,
                    relevance VARCHAR(32) DEFAULT NULL,
                    comment CLOB DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE,
                    FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_COACH_SESSION_FEEDBACK_WORKSPACE_USER_GOAL ON coach_session_feedback (workspace_id, user_id, goal_id)');
            $this->addSql('CREATE INDEX IDX_COACH_SESSION_FEEDBACK_SESSION ON coach_session_feedback (session_id)');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('coach_session_feedback')) {
            $this->addSql('DROP TABLE coach_session_feedback');
        }

        if ($schema->hasTable('activity_learning_sources')) {
            $this->addSql('DROP TABLE activity_learning_sources');
        }

        if ($schema->hasTable('coach_cards')) {
            $this->addSql('DROP TABLE coach_cards');
        }

        if ($schema->hasTable('coach_sessions')) {
            $this->addSql('DROP TABLE coach_sessions');
        }

        if ($schema->hasTable('learning_goals')) {
            $this->addSql('DROP TABLE learning_goals');
        }
    }
}
