<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44840 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds privacy-safe generation result feedback and its admin triage workflow.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('generation_feedback')) {
            return;
        }

        $this->addSql("CREATE TABLE generation_feedback (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            library_item_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            workspace_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            user_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            assignee_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)',
            sentiment VARCHAR(16) NOT NULL,
            category VARCHAR(32) NOT NULL,
            comment LONGTEXT DEFAULT NULL,
            surface VARCHAR(24) NOT NULL,
            result_type VARCHAR(24) NOT NULL,
            ui_version VARCHAR(32) NOT NULL,
            model VARCHAR(255) DEFAULT NULL,
            error_code VARCHAR(64) DEFAULT NULL,
            result_state SMALLINT NOT NULL,
            status VARCHAR(16) NOT NULL,
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            UNIQUE INDEX UNIQ_GENERATION_FEEDBACK_ITEM_USER (library_item_id, user_id),
            INDEX IDX_GENERATION_FEEDBACK_TRIAGE (status, updated_at),
            INDEX IDX_GENERATION_FEEDBACK_WORKSPACE (workspace_id, created_at),
            INDEX IDX_GENERATION_FEEDBACK_ASSIGNEE (assignee_id, status),
            INDEX IDX_GENERATION_FEEDBACK_USER (user_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql(
            'ALTER TABLE generation_feedback '
            . 'ADD CONSTRAINT FK_GENERATION_FEEDBACK_ITEM '
            . 'FOREIGN KEY (library_item_id) REFERENCES library_item (id) ON DELETE CASCADE'
        );
        $this->addSql(
            'ALTER TABLE generation_feedback '
            . 'ADD CONSTRAINT FK_GENERATION_FEEDBACK_WORKSPACE '
            . 'FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE'
        );
        $this->addSql(
            'ALTER TABLE generation_feedback '
            . 'ADD CONSTRAINT FK_GENERATION_FEEDBACK_USER '
            . 'FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE'
        );
        $this->addSql(
            'ALTER TABLE generation_feedback '
            . 'ADD CONSTRAINT FK_GENERATION_FEEDBACK_ASSIGNEE '
            . 'FOREIGN KEY (assignee_id) REFERENCES user (id) ON DELETE SET NULL'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('generation_feedback')) {
            $this->addSql('DROP TABLE generation_feedback');
        }
    }
}
