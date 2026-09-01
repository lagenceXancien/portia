<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                    id BINARY(16) NOT NULL,
                    folder_id BINARY(16) NOT NULL,
                    user_id BINARY(16) DEFAULT NULL,
                    artifact_item_id BINARY(16) DEFAULT NULL,
                    title VARCHAR(255) NOT NULL,
                    description LONGTEXT DEFAULT NULL,
                    state VARCHAR(32) NOT NULL,
                    priority VARCHAR(32) NOT NULL,
                    due_at DATETIME DEFAULT NULL,
                    starts_at DATETIME DEFAULT NULL,
                    ends_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_WORK_FOLDER_WORK_FOLDER_STATE (folder_id, state),
                    INDEX IDX_WORK_FOLDER_WORK_FOLDER_DUE (folder_id, due_at),
                    INDEX IDX_WORK_FOLDER_WORK_FOLDER (folder_id),
                    INDEX IDX_WORK_FOLDER_WORK_USER (user_id),
                    INDEX IDX_WORK_FOLDER_WORK_ARTIFACT (artifact_item_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE work_folder_work ADD CONSTRAINT FK_WORK_FOLDER_WORK_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE work_folder_work ADD CONSTRAINT FK_WORK_FOLDER_WORK_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL');
            $this->addSql('ALTER TABLE work_folder_work ADD CONSTRAINT FK_WORK_FOLDER_WORK_ARTIFACT FOREIGN KEY (artifact_item_id) REFERENCES work_folder_item (id) ON DELETE SET NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_work')) {
            $this->addSql('ALTER TABLE work_folder_work DROP FOREIGN KEY FK_WORK_FOLDER_WORK_FOLDER');
            $this->addSql('ALTER TABLE work_folder_work DROP FOREIGN KEY FK_WORK_FOLDER_WORK_USER');
            $this->addSql('ALTER TABLE work_folder_work DROP FOREIGN KEY FK_WORK_FOLDER_WORK_ARTIFACT');
            $this->addSql('DROP TABLE work_folder_work');
        }
    }
}
