<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Who must do a task, and when they were last reminded (trou n°8, 23/10). Existing tasks go to their creator. */
final class Version46810 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Work folder task assignee and reminder sent date.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->hasTable('work_folder_task') ? $schema->getTable('work_folder_task') : null;
        if ($table === null) {
            return;
        }
        if (!$table->hasColumn('assignee_id')) {
            $this->addSql('ALTER TABLE work_folder_task ADD assignee_id BINARY(16) DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_TASK_ASSIGNEE ON work_folder_task (assignee_id, status)');
            $this->addSql('ALTER TABLE work_folder_task ADD CONSTRAINT FK_WORK_FOLDER_TASK_ASSIGNEE FOREIGN KEY (assignee_id) REFERENCES user (id) ON DELETE SET NULL');
            $this->addSql('UPDATE work_folder_task SET assignee_id = user_id');
        }
        if (!$table->hasColumn('reminder_sent_at')) {
            $this->addSql('ALTER TABLE work_folder_task ADD reminder_sent_at DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
