<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Portia on the computer, 24/11 (Yves: « les dossiers de l'ordinateur deviennent des dossiers de projet »): a folder
 * of a person's computer filed in a project. Personal: only its owner can reach that computer, so only they see it.
 */
final class Version46980 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Companion: computer folders filed in projects.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('companion_project_folder')) {
            return;
        }
        $this->addSql(
            'CREATE TABLE companion_project_folder ('
            . 'id BINARY(16) NOT NULL, '
            . 'work_folder_id BINARY(16) NOT NULL, '
            . 'device_id BINARY(16) NOT NULL, '
            . 'user_id BINARY(16) NOT NULL, '
            . 'path VARCHAR(500) NOT NULL, '
            . 'label VARCHAR(80) NOT NULL, '
            . 'created_at DATETIME NOT NULL, '
            . 'PRIMARY KEY(id), '
            . 'INDEX IDX_COMPANION_PROJECT_FOLDER(work_folder_id,user_id), '
            . 'CONSTRAINT FK_COMPANION_PROJECT_FOLDER_FOLDER FOREIGN KEY(work_folder_id) REFERENCES work_folder(id) ON DELETE CASCADE, '
            . 'CONSTRAINT FK_COMPANION_PROJECT_FOLDER_DEVICE FOREIGN KEY(device_id) REFERENCES companion_device(id) ON DELETE CASCADE, '
            . 'CONSTRAINT FK_COMPANION_PROJECT_FOLDER_USER FOREIGN KEY(user_id) REFERENCES user(id) ON DELETE CASCADE'
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB'
        );
    }

    public function down(Schema $schema): void
    {
    }
}
