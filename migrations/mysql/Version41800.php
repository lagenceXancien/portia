<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        if (!$schema->hasTable('learning_activities')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_activities (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    goal_id BINARY(16) NOT NULL,
                    session_id BINARY(16) NOT NULL,
                    type VARCHAR(64) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    instruction LONGTEXT NOT NULL,
                    interaction_mode VARCHAR(64) NOT NULL,
                    payload_json JSON DEFAULT NULL,
                    hidden_rubric_json JSON DEFAULT NULL,
                    position INT DEFAULT 0 NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_LEARNING_ACTIVITIES_WORKSPACE_USER_GOAL (workspace_id, user_id, goal_id),
                    INDEX IDX_LEARNING_ACTIVITIES_SESSION_POSITION (session_id, position),
                    INDEX IDX_LEARNING_ACTIVITIES_GOAL_TYPE (goal_id, type),
                    INDEX IDX_LEARNING_ACTIVITIES_GOAL_STATUS (goal_id, status),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE learning_activities ADD CONSTRAINT FK_LEARNING_ACTIVITIES_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_activities ADD CONSTRAINT FK_LEARNING_ACTIVITIES_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_activities ADD CONSTRAINT FK_LEARNING_ACTIVITIES_GOAL FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_activities ADD CONSTRAINT FK_LEARNING_ACTIVITIES_SESSION FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('learning_activity_attempts')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_activity_attempts (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    goal_id BINARY(16) NOT NULL,
                    session_id BINARY(16) NOT NULL,
                    activity_id BINARY(16) NOT NULL,
                    answer_text LONGTEXT DEFAULT NULL,
                    answer_json JSON DEFAULT NULL,
                    evaluation_json JSON DEFAULT NULL,
                    score SMALLINT DEFAULT NULL,
                    verdict VARCHAR(32) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    INDEX IDX_LEARNING_ATTEMPTS_WORKSPACE_USER_GOAL (workspace_id, user_id, goal_id),
                    INDEX IDX_LEARNING_ATTEMPTS_SESSION_CREATED (session_id, created_at),
                    INDEX IDX_LEARNING_ATTEMPTS_ACTIVITY_CREATED (activity_id, created_at),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE learning_activity_attempts ADD CONSTRAINT FK_LEARNING_ATTEMPTS_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_activity_attempts ADD CONSTRAINT FK_LEARNING_ATTEMPTS_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_activity_attempts ADD CONSTRAINT FK_LEARNING_ATTEMPTS_GOAL FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_activity_attempts ADD CONSTRAINT FK_LEARNING_ATTEMPTS_SESSION FOREIGN KEY (session_id) REFERENCES coach_sessions (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_activity_attempts ADD CONSTRAINT FK_LEARNING_ATTEMPTS_ACTIVITY FOREIGN KEY (activity_id) REFERENCES learning_activities (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('learning_memory_cards')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_memory_cards (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    goal_id BINARY(16) NOT NULL,
                    source_session_id BINARY(16) DEFAULT NULL,
                    source_activity_id BINARY(16) DEFAULT NULL,
                    front LONGTEXT NOT NULL,
                    back LONGTEXT NOT NULL,
                    context LONGTEXT DEFAULT NULL,
                    difficulty VARCHAR(32) NOT NULL,
                    mastery_score SMALLINT DEFAULT 0 NOT NULL,
                    next_review_at DATETIME DEFAULT NULL,
                    last_reviewed_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_LEARNING_MEMORY_WORKSPACE_USER_GOAL (workspace_id, user_id, goal_id),
                    INDEX IDX_LEARNING_MEMORY_GOAL_NEXT_REVIEW (goal_id, next_review_at),
                    INDEX IDX_LEARNING_MEMORY_SOURCE_SESSION (source_session_id),
                    INDEX IDX_LEARNING_MEMORY_SOURCE_ACTIVITY (source_activity_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE learning_memory_cards ADD CONSTRAINT FK_LEARNING_MEMORY_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_memory_cards ADD CONSTRAINT FK_LEARNING_MEMORY_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_memory_cards ADD CONSTRAINT FK_LEARNING_MEMORY_GOAL FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_memory_cards ADD CONSTRAINT FK_LEARNING_MEMORY_SOURCE_SESSION FOREIGN KEY (source_session_id) REFERENCES coach_sessions (id) ON DELETE SET NULL');
            $this->addSql('ALTER TABLE learning_memory_cards ADD CONSTRAINT FK_LEARNING_MEMORY_SOURCE_ACTIVITY FOREIGN KEY (source_activity_id) REFERENCES learning_activities (id) ON DELETE SET NULL');
        }

        if (!$schema->hasTable('learning_mastery_snapshots')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE learning_mastery_snapshots (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    goal_id BINARY(16) NOT NULL,
                    target_key VARCHAR(120) NOT NULL,
                    target_label VARCHAR(255) NOT NULL,
                    mastery_score SMALLINT DEFAULT 0 NOT NULL,
                    evidence_json JSON DEFAULT NULL,
                    updated_at DATETIME NOT NULL,
                    UNIQUE INDEX UNIQ_LEARNING_MASTERY_GOAL_TARGET (goal_id, target_key),
                    INDEX IDX_LEARNING_MASTERY_WORKSPACE_USER_GOAL (workspace_id, user_id, goal_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE learning_mastery_snapshots ADD CONSTRAINT FK_LEARNING_MASTERY_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_mastery_snapshots ADD CONSTRAINT FK_LEARNING_MASTERY_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE learning_mastery_snapshots ADD CONSTRAINT FK_LEARNING_MASTERY_GOAL FOREIGN KEY (goal_id) REFERENCES learning_goals (id) ON DELETE CASCADE');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('learning_mastery_snapshots')) {
            $this->addSql('ALTER TABLE learning_mastery_snapshots DROP FOREIGN KEY FK_LEARNING_MASTERY_WORKSPACE');
            $this->addSql('ALTER TABLE learning_mastery_snapshots DROP FOREIGN KEY FK_LEARNING_MASTERY_USER');
            $this->addSql('ALTER TABLE learning_mastery_snapshots DROP FOREIGN KEY FK_LEARNING_MASTERY_GOAL');
            $this->addSql('DROP TABLE learning_mastery_snapshots');
        }

        if ($schema->hasTable('learning_memory_cards')) {
            $this->addSql('ALTER TABLE learning_memory_cards DROP FOREIGN KEY FK_LEARNING_MEMORY_WORKSPACE');
            $this->addSql('ALTER TABLE learning_memory_cards DROP FOREIGN KEY FK_LEARNING_MEMORY_USER');
            $this->addSql('ALTER TABLE learning_memory_cards DROP FOREIGN KEY FK_LEARNING_MEMORY_GOAL');
            $this->addSql('ALTER TABLE learning_memory_cards DROP FOREIGN KEY FK_LEARNING_MEMORY_SOURCE_SESSION');
            $this->addSql('ALTER TABLE learning_memory_cards DROP FOREIGN KEY FK_LEARNING_MEMORY_SOURCE_ACTIVITY');
            $this->addSql('DROP TABLE learning_memory_cards');
        }

        if ($schema->hasTable('learning_activity_attempts')) {
            $this->addSql('ALTER TABLE learning_activity_attempts DROP FOREIGN KEY FK_LEARNING_ATTEMPTS_WORKSPACE');
            $this->addSql('ALTER TABLE learning_activity_attempts DROP FOREIGN KEY FK_LEARNING_ATTEMPTS_USER');
            $this->addSql('ALTER TABLE learning_activity_attempts DROP FOREIGN KEY FK_LEARNING_ATTEMPTS_GOAL');
            $this->addSql('ALTER TABLE learning_activity_attempts DROP FOREIGN KEY FK_LEARNING_ATTEMPTS_SESSION');
            $this->addSql('ALTER TABLE learning_activity_attempts DROP FOREIGN KEY FK_LEARNING_ATTEMPTS_ACTIVITY');
            $this->addSql('DROP TABLE learning_activity_attempts');
        }

        if ($schema->hasTable('learning_activities')) {
            $this->addSql('ALTER TABLE learning_activities DROP FOREIGN KEY FK_LEARNING_ACTIVITIES_WORKSPACE');
            $this->addSql('ALTER TABLE learning_activities DROP FOREIGN KEY FK_LEARNING_ACTIVITIES_USER');
            $this->addSql('ALTER TABLE learning_activities DROP FOREIGN KEY FK_LEARNING_ACTIVITIES_GOAL');
            $this->addSql('ALTER TABLE learning_activities DROP FOREIGN KEY FK_LEARNING_ACTIVITIES_SESSION');
            $this->addSql('DROP TABLE learning_activities');
        }
    }
}
