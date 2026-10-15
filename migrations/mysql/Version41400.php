<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add native client folder profile and contacts';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('work_folder')) {
            $table = $schema->getTable('work_folder');

            if (!$table->hasColumn('client_website')) {
                $this->addSql('ALTER TABLE work_folder ADD client_website VARCHAR(255) DEFAULT NULL');
            }

            if (!$table->hasColumn('client_industry')) {
                $this->addSql('ALTER TABLE work_folder ADD client_industry VARCHAR(255) DEFAULT NULL');
            }

            if (!$table->hasColumn('client_primary_need')) {
                $this->addSql('ALTER TABLE work_folder ADD client_primary_need LONGTEXT DEFAULT NULL');
            }
        }

        if (!$schema->hasTable('work_folder_contact')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder_contact (
                    id BINARY(16) NOT NULL,
                    folder_id BINARY(16) NOT NULL,
                    name VARCHAR(255) NOT NULL,
                    email VARCHAR(255) DEFAULT NULL,
                    phone VARCHAR(80) DEFAULT NULL,
                    role VARCHAR(255) DEFAULT NULL,
                    notes LONGTEXT DEFAULT NULL,
                    is_primary TINYINT(1) DEFAULT 0 NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_WORK_FOLDER_CONTACT_FOLDER_PRIMARY (folder_id, is_primary),
                    INDEX IDX_WORK_FOLDER_CONTACT_FOLDER (folder_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE work_folder_contact ADD CONSTRAINT FK_WORK_FOLDER_CONTACT_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
        }

    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_contact')) {
            $this->addSql('ALTER TABLE work_folder_contact DROP FOREIGN KEY FK_WORK_FOLDER_CONTACT_FOLDER');
            $this->addSql('DROP TABLE work_folder_contact');
        }

        if ($schema->hasTable('work_folder')) {
            $table = $schema->getTable('work_folder');

            if ($table->hasColumn('client_website')) {
                $this->addSql('ALTER TABLE work_folder DROP client_website');
            }

            if ($table->hasColumn('client_industry')) {
                $this->addSql('ALTER TABLE work_folder DROP client_industry');
            }

            if ($table->hasColumn('client_primary_need')) {
                $this->addSql('ALTER TABLE work_folder DROP client_primary_need');
            }
        }

    }
}
