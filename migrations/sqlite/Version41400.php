<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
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
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('work_folder')) {
            $table = $schema->getTable('work_folder');

            if (!$table->hasColumn('client_website')) {
                $this->addSql('ALTER TABLE work_folder ADD COLUMN client_website VARCHAR(255) DEFAULT NULL');
            }

            if (!$table->hasColumn('client_industry')) {
                $this->addSql('ALTER TABLE work_folder ADD COLUMN client_industry VARCHAR(255) DEFAULT NULL');
            }

            if (!$table->hasColumn('client_primary_need')) {
                $this->addSql('ALTER TABLE work_folder ADD COLUMN client_primary_need CLOB DEFAULT NULL');
            }
        }

        if (!$schema->hasTable('work_folder_contact')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder_contact (
                    id BLOB NOT NULL PRIMARY KEY,
                    folder_id BLOB NOT NULL,
                    name VARCHAR(255) NOT NULL,
                    email VARCHAR(255) DEFAULT NULL,
                    phone VARCHAR(80) DEFAULT NULL,
                    role VARCHAR(255) DEFAULT NULL,
                    notes CLOB DEFAULT NULL,
                    is_primary BOOLEAN DEFAULT 0 NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_CONTACT_FOLDER_PRIMARY ON work_folder_contact (folder_id, is_primary)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_CONTACT_FOLDER ON work_folder_contact (folder_id)');
        }

    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('work_folder_contact')) {
            $this->addSql('DROP TABLE work_folder_contact');
        }
    }
}
