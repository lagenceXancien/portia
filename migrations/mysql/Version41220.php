<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        if (!$schema->hasTable('work_folder_task')) {
            return;
        }

        if (
            $schema->hasTable('work_folder_link')
            && $schema->getTable('work_folder_link')->hasColumn('task_id')
        ) {
            $this->addSql(<<<'SQL'
                DELETE link
                FROM work_folder_link link
                INNER JOIN work_folder_task task ON task.id = link.task_id
                WHERE task.document_id IS NULL
            SQL);
        }

        $this->addSql('DELETE FROM work_folder_task WHERE document_id IS NULL');
        $this->addSql('ALTER TABLE work_folder_task DROP FOREIGN KEY FK_WORK_FOLDER_TASK_DOCUMENT');
        $this->addSql('ALTER TABLE work_folder_task MODIFY document_id BINARY(16) NOT NULL');
        $this->addSql('ALTER TABLE work_folder_task ADD CONSTRAINT FK_WORK_FOLDER_TASK_DOCUMENT FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder_task')) {
            return;
        }

        $this->addSql('ALTER TABLE work_folder_task DROP FOREIGN KEY FK_WORK_FOLDER_TASK_DOCUMENT');
        $this->addSql('ALTER TABLE work_folder_task MODIFY document_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE work_folder_task ADD CONSTRAINT FK_WORK_FOLDER_TASK_DOCUMENT FOREIGN KEY (document_id) REFERENCES library_item (id) ON DELETE SET NULL');
    }
}
