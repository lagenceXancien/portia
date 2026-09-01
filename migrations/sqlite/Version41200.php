<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add canonical work folder tasks and task-scoped links';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder_task')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder_task (
                    id BLOB NOT NULL PRIMARY KEY,
                    folder_id BLOB NOT NULL,
                    document_id BLOB NOT NULL,
                    user_id BLOB DEFAULT NULL,
                    title VARCHAR(255) NOT NULL,
                    description CLOB DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    priority VARCHAR(32) NOT NULL,
                    due_at DATETIME DEFAULT NULL,
                    remind_at DATETIME DEFAULT NULL,
                    completed_at DATETIME DEFAULT NULL,
                    sort_order INTEGER DEFAULT 0 NOT NULL,
                    metadata CLOB DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE,
                    FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_FOLDER_STATUS ON work_folder_task (folder_id, status)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_FOLDER_DUE ON work_folder_task (folder_id, due_at)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_FOLDER_SORT ON work_folder_task (folder_id, sort_order)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_FOLDER ON work_folder_task (folder_id)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_DOCUMENT ON work_folder_task (document_id)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_USER ON work_folder_task (user_id)');
        }

        if ($schema->hasTable('work_folder_link') && !$schema->getTable('work_folder_link')->hasColumn('task_id')) {
            $this->addSql('ALTER TABLE work_folder_link ADD COLUMN task_id BLOB DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_LINK_TASK ON work_folder_link (task_id)');
        }

        // Legacy work rows are backfilled by Version41210, after the task table
        // and task-scoped links are available.
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_task')) {
            $this->addSql('DROP TABLE work_folder_task');
        }
    }
}
