<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        if (!$schema->hasTable('learning_goals')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_goals (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    goal_type VARCHAR(64) NOT NULL,
                    coach_type VARCHAR(64) NOT NULL,
                    job_title VARCHAR(255) DEFAULT NULL,
                    responsibilities LONGTEXT DEFAULT NULL,
                    current_level VARCHAR(120) DEFAULT NULL,
                    desired_outcome LONGTEXT DEFAULT NULL,
                    frequency VARCHAR(32) NOT NULL,
                    schedule_time VARCHAR(8) DEFAULT NULL,
                    schedule_days JSON DEFAULT NULL,
                    intensity VARCHAR(32) NOT NULL,
                    allowed_source_types JSON DEFAULT NULL,
                    excluded_project_ids JSON DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_LEARNING_GOALS_WORKSPACE_USER_STATUS (workspace_id, user_id, status),
                    INDEX IDX_LEARNING_GOALS_WORKSPACE_TYPE (workspace_id, goal_type),
                    INDEX IDX_LEARNING_GOALS_USER_STATUS (user_id, status),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE learning_goals ADD CONSTRAINT FK_LEARNING_GOALS_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_goals ADD CONSTRAINT FK_LEARNING_GOALS_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('coach_sessions')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE coach_sessions (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    goal_id BINARY(16) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    coach_type VARCHAR(64) NOT NULL,
                    session_type VARCHAR(64) NOT NULL,
                    source_period_start DATETIME DEFAULT NULL,
                    source_period_end DATETIME DEFAULT NULL,
                    content JSON DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    relevance_score SMALLINT DEFAULT NULL,
                    generated_at DATETIME NOT NULL,
                    started_at DATETIME DEFAULT NULL,
                    completed_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_COACH_SESSIONS_WORKSPACE_USER_GOAL (workspace_id, user_id, goal_id),
                    INDEX IDX_COACH_SESSIONS_GOAL_STATUS (goal_id, status),
                    INDEX IDX_COACH_SESSIONS_GOAL_GENERATED (goal_id, generated_at),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE coach_sessions ADD CONSTRAINT FK_COACH_SESSIONS_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_sessions ADD CONSTRAINT FK_COACH_SESSIONS_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_sessions ADD CONSTRAINT FK_COACH_SESSIONS_GOAL FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('coach_cards')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE coach_cards (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    goal_id BINARY(16) NOT NULL,
                    session_id BINARY(16) NOT NULL,
                    type VARCHAR(32) NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    prompt LONGTEXT NOT NULL,
                    expected_answer LONGTEXT DEFAULT NULL,
                    user_answer LONGTEXT DEFAULT NULL,
                    correction LONGTEXT DEFAULT NULL,
                    metadata JSON DEFAULT NULL,
                    position INT DEFAULT 0 NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_COACH_CARDS_WORKSPACE_USER_GOAL (workspace_id, user_id, goal_id),
                    INDEX IDX_COACH_CARDS_SESSION_POSITION (session_id, position),
                    INDEX IDX_COACH_CARDS_GOAL_TYPE (goal_id, type),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE coach_cards ADD CONSTRAINT FK_COACH_CARDS_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_cards ADD CONSTRAINT FK_COACH_CARDS_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_cards ADD CONSTRAINT FK_COACH_CARDS_GOAL FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_cards ADD CONSTRAINT FK_COACH_CARDS_SESSION FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('activity_learning_sources')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE activity_learning_sources (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    source_type VARCHAR(64) NOT NULL,
                    source_id VARCHAR(64) DEFAULT NULL,
                    source_title VARCHAR(255) DEFAULT NULL,
                    source_text LONGTEXT NOT NULL,
                    sensitivity_level VARCHAR(32) NOT NULL,
                    metadata JSON DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    INDEX IDX_ACTIVITY_LEARNING_SOURCES_WORKSPACE_USER_TYPE (workspace_id, user_id, source_type),
                    INDEX IDX_ACTIVITY_LEARNING_SOURCES_WORKSPACE_USER_CREATED (workspace_id, user_id, created_at),
                    INDEX IDX_ACTIVITY_LEARNING_SOURCES_SOURCE (source_type, source_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE activity_learning_sources ADD CONSTRAINT FK_ACTIVITY_LEARNING_SOURCES_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE activity_learning_sources ADD CONSTRAINT FK_ACTIVITY_LEARNING_SOURCES_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('coach_session_feedback')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE coach_session_feedback (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    goal_id BINARY(16) NOT NULL,
                    session_id BINARY(16) NOT NULL,
                    rating VARCHAR(32) NOT NULL,
                    difficulty VARCHAR(32) DEFAULT NULL,
                    relevance VARCHAR(32) DEFAULT NULL,
                    comment LONGTEXT DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    INDEX IDX_COACH_SESSION_FEEDBACK_WORKSPACE_USER_GOAL (workspace_id, user_id, goal_id),
                    INDEX IDX_COACH_SESSION_FEEDBACK_SESSION (session_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE coach_session_feedback ADD CONSTRAINT FK_COACH_SESSION_FEEDBACK_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_session_feedback ADD CONSTRAINT FK_COACH_SESSION_FEEDBACK_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_session_feedback ADD CONSTRAINT FK_COACH_SESSION_FEEDBACK_GOAL FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE coach_session_feedback ADD CONSTRAINT FK_COACH_SESSION_FEEDBACK_SESSION FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE CASCADE');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('coach_session_feedback')) {
            $this->addSql('ALTER TABLE coach_session_feedback DROP FOREIGN KEY FK_COACH_SESSION_FEEDBACK_WORKSPACE');
            $this->addSql('ALTER TABLE coach_session_feedback DROP FOREIGN KEY FK_COACH_SESSION_FEEDBACK_USER');
            $this->addSql('ALTER TABLE coach_session_feedback DROP FOREIGN KEY FK_COACH_SESSION_FEEDBACK_GOAL');
            $this->addSql('ALTER TABLE coach_session_feedback DROP FOREIGN KEY FK_COACH_SESSION_FEEDBACK_SESSION');
            $this->addSql('DROP TABLE coach_session_feedback');
        }

        if ($schema->hasTable('activity_learning_sources')) {
            $this->addSql('ALTER TABLE activity_learning_sources DROP FOREIGN KEY FK_ACTIVITY_LEARNING_SOURCES_WORKSPACE');
            $this->addSql('ALTER TABLE activity_learning_sources DROP FOREIGN KEY FK_ACTIVITY_LEARNING_SOURCES_USER');
            $this->addSql('DROP TABLE activity_learning_sources');
        }

        if ($schema->hasTable('coach_cards')) {
            $this->addSql('ALTER TABLE coach_cards DROP FOREIGN KEY FK_COACH_CARDS_WORKSPACE');
            $this->addSql('ALTER TABLE coach_cards DROP FOREIGN KEY FK_COACH_CARDS_USER');
            $this->addSql('ALTER TABLE coach_cards DROP FOREIGN KEY FK_COACH_CARDS_GOAL');
            $this->addSql('ALTER TABLE coach_cards DROP FOREIGN KEY FK_COACH_CARDS_SESSION');
            $this->addSql('DROP TABLE coach_cards');
        }

        if ($schema->hasTable('coach_sessions')) {
            $this->addSql('ALTER TABLE coach_sessions DROP FOREIGN KEY FK_COACH_SESSIONS_WORKSPACE');
            $this->addSql('ALTER TABLE coach_sessions DROP FOREIGN KEY FK_COACH_SESSIONS_USER');
            $this->addSql('ALTER TABLE coach_sessions DROP FOREIGN KEY FK_COACH_SESSIONS_GOAL');
            $this->addSql('DROP TABLE coach_sessions');
        }

        if ($schema->hasTable('learning_goals')) {
            $this->addSql('ALTER TABLE learning_goals DROP FOREIGN KEY FK_LEARNING_GOALS_WORKSPACE');
            $this->addSql('ALTER TABLE learning_goals DROP FOREIGN KEY FK_LEARNING_GOALS_USER');
            $this->addSql('DROP TABLE learning_goals');
        }
    }
}
