<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                    id BINARY(16) NOT NULL,
                    folder_id BINARY(16) NOT NULL,
                    document_id BINARY(16) NOT NULL,
                    user_id BINARY(16) DEFAULT NULL,
                    title VARCHAR(255) NOT NULL,
                    description LONGTEXT DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    priority VARCHAR(32) NOT NULL,
                    due_at DATETIME DEFAULT NULL,
                    remind_at DATETIME DEFAULT NULL,
                    completed_at DATETIME DEFAULT NULL,
                    sort_order INT DEFAULT 0 NOT NULL,
                    metadata JSON DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_WORK_FOLDER_TASK_FOLDER_STATUS (folder_id, status),
                    INDEX IDX_WORK_FOLDER_TASK_FOLDER_DUE (folder_id, due_at),
                    INDEX IDX_WORK_FOLDER_TASK_FOLDER_SORT (folder_id, sort_order),
                    INDEX IDX_WORK_FOLDER_TASK_FOLDER (folder_id),
                    INDEX IDX_WORK_FOLDER_TASK_DOCUMENT (document_id),
                    INDEX IDX_WORK_FOLDER_TASK_USER (user_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE work_folder_task ADD CONSTRAINT FK_WORK_FOLDER_TASK_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE work_folder_task ADD CONSTRAINT FK_WORK_FOLDER_TASK_DOCUMENT FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE work_folder_task ADD CONSTRAINT FK_WORK_FOLDER_TASK_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL');
        }

        if ($schema->hasTable('work_folder_link') && !$schema->getTable('work_folder_link')->hasColumn('task_id')) {
            $this->addSql('ALTER TABLE work_folder_link ADD task_id BINARY(16) DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_LINK_TASK ON work_folder_link (task_id)');
            $this->addSql('ALTER TABLE work_folder_link ADD CONSTRAINT FK_WORK_FOLDER_LINK_TASK FOREIGN KEY (task_id) REFERENCES work_folder_task (id) ON DELETE CASCADE');
        }

        // Legacy work rows are backfilled by Version41210, after the task table
        // and task-scoped links are available.
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_link') && $schema->getTable('work_folder_link')->hasColumn('task_id')) {
            $this->addSql('ALTER TABLE work_folder_link DROP FOREIGN KEY FK_WORK_FOLDER_LINK_TASK');
            $this->addSql('DROP INDEX IDX_WORK_FOLDER_LINK_TASK ON work_folder_link');
            $this->addSql('ALTER TABLE work_folder_link DROP task_id');
        }

        if ($schema->hasTable('work_folder_task')) {
            $this->addSql('ALTER TABLE work_folder_task DROP FOREIGN KEY FK_WORK_FOLDER_TASK_FOLDER');
            $this->addSql('ALTER TABLE work_folder_task DROP FOREIGN KEY FK_WORK_FOLDER_TASK_DOCUMENT');
            $this->addSql('ALTER TABLE work_folder_task DROP FOREIGN KEY FK_WORK_FOLDER_TASK_USER');
            $this->addSql('DROP TABLE work_folder_task');
        }
    }
}
