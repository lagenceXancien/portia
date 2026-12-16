<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Several people on a task (Yves 24/11): the others beside its assignee. Finished by one, finished for all, so a
 * task keeps one status; this table only says who else has it in « My tasks ».
 */
final class Version46960 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Work folder task co-assignees.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_task_assignee') || !$schema->hasTable('work_folder_task')) {
            return;
        }
        $this->addSql(
            'CREATE TABLE work_folder_task_assignee ('
            . 'task_id BINARY(16) NOT NULL, '
            . 'user_id BINARY(16) NOT NULL, '
            . 'PRIMARY KEY(task_id, user_id), '
            . 'INDEX IDX_WORK_FOLDER_TASK_ASSIGNEE_USER(user_id), '
            . 'CONSTRAINT FK_WORK_FOLDER_TASK_ASSIGNEE_TASK FOREIGN KEY(task_id) REFERENCES work_folder_task(id) ON DELETE CASCADE, '
            . 'CONSTRAINT FK_WORK_FOLDER_TASK_ASSIGNEE_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE'
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB'
        );
    }

    public function down(Schema $schema): void
    {
    }
}
