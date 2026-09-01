<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add work folder works';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder_work')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder_work (
                    id BLOB NOT NULL PRIMARY KEY,
                    folder_id BLOB NOT NULL,
                    user_id BLOB DEFAULT NULL,
                    artifact_item_id BLOB DEFAULT NULL,
                    title VARCHAR(255) NOT NULL,
                    description CLOB DEFAULT NULL,
                    state VARCHAR(32) NOT NULL,
                    priority VARCHAR(32) NOT NULL,
                    due_at DATETIME DEFAULT NULL,
                    starts_at DATETIME DEFAULT NULL,
                    ends_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL,
                    FOREIGN KEY (artifact_item_id) REFERENCES work_folder_item (id) ON DELETE SET NULL
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORK_FOLDER_STATE ON work_folder_work (folder_id, state)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORK_FOLDER_DUE ON work_folder_work (folder_id, due_at)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORK_FOLDER ON work_folder_work (folder_id)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORK_USER ON work_folder_work (user_id)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORK_ARTIFACT ON work_folder_work (artifact_item_id)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_work')) {
            $this->addSql('DROP TABLE work_folder_work');
        }
    }
}
