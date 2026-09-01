<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41220 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Require project tasks to keep their editor document';
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if (!$schema->hasTable('work_folder_task')) {
            return;
        }

        if (
            $schema->hasTable('work_folder_link')
            && $schema->getTable('work_folder_link')->hasColumn('task_id')
        ) {
            $this->addSql(<<<'SQL'
                DELETE FROM work_folder_link
                WHERE task_id IN (
                    SELECT id FROM work_folder_task WHERE document_id IS NULL
                )
            SQL);
        }

        $this->addSql('DELETE FROM work_folder_task WHERE document_id IS NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE work_folder_task_new (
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
        $this->copyTasksInto('work_folder_task_new');
        $this->addSql('DROP TABLE work_folder_task');
        $this->addSql('ALTER TABLE work_folder_task_new RENAME TO work_folder_task');
        $this->createIndexes();
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if (!$schema->hasTable('work_folder_task')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE work_folder_task_new (
                id BLOB NOT NULL PRIMARY KEY,
                folder_id BLOB NOT NULL,
                document_id BLOB DEFAULT NULL,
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
                FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE SET NULL,
                FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
            )
        SQL);
        $this->copyTasksInto('work_folder_task_new');
        $this->addSql('DROP TABLE work_folder_task');
        $this->addSql('ALTER TABLE work_folder_task_new RENAME TO work_folder_task');
        $this->createIndexes();
    }

    private function copyTasksInto(string $table): void
    {
        $this->addSql(<<<SQL
            INSERT INTO {$table} (
                id, folder_id, document_id, user_id, title, description,
                status, priority, due_at, remind_at, completed_at, sort_order,
                metadata, created_at, updated_at
            )
            SELECT
                id, folder_id, document_id, user_id, title, description,
                status, priority, due_at, remind_at, completed_at, sort_order,
                metadata, created_at, updated_at
            FROM work_folder_task
        SQL);
    }

    private function createIndexes(): void
    {
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_FOLDER_STATUS ON work_folder_task (folder_id, status)');
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_FOLDER_DUE ON work_folder_task (folder_id, due_at)');
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_FOLDER_SORT ON work_folder_task (folder_id, sort_order)');
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_FOLDER ON work_folder_task (folder_id)');
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_DOCUMENT ON work_folder_task (document_id)');
        $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_USER ON work_folder_task (user_id)');
    }
}
