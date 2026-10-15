<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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

        $this->addSql('CREATE TABLE generation_feedback (
            id BLOB NOT NULL,
            library_item_id BLOB NOT NULL,
            workspace_id BLOB NOT NULL,
            user_id BLOB NOT NULL,
            assignee_id BLOB DEFAULT NULL,
            sentiment VARCHAR(16) NOT NULL,
            category VARCHAR(32) NOT NULL,
            comment CLOB DEFAULT NULL,
            surface VARCHAR(24) NOT NULL,
            result_type VARCHAR(24) NOT NULL,
            ui_version VARCHAR(32) NOT NULL,
            model VARCHAR(255) DEFAULT NULL,
            error_code VARCHAR(64) DEFAULT NULL,
            result_state SMALLINT NOT NULL,
            status VARCHAR(16) NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY(id),
            FOREIGN KEY (library_item_id) REFERENCES library_item (id) ON DELETE CASCADE,
            FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
            FOREIGN KEY (assignee_id) REFERENCES user (id) ON DELETE SET NULL
        )');
        $this->addSql(
            'CREATE UNIQUE INDEX UNIQ_GENERATION_FEEDBACK_ITEM_USER '
            . 'ON generation_feedback (library_item_id, user_id)'
        );
        $this->addSql('CREATE INDEX IDX_GENERATION_FEEDBACK_TRIAGE ON generation_feedback (status, updated_at)');
        $this->addSql(
            'CREATE INDEX IDX_GENERATION_FEEDBACK_WORKSPACE '
            . 'ON generation_feedback (workspace_id, created_at)'
        );
        $this->addSql('CREATE INDEX IDX_GENERATION_FEEDBACK_ASSIGNEE ON generation_feedback (assignee_id, status)');
        $this->addSql('CREATE INDEX IDX_GENERATION_FEEDBACK_USER ON generation_feedback (user_id)');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('generation_feedback')) {
            $this->addSql('DROP TABLE generation_feedback');
        }
    }
}
