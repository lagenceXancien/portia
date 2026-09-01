<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add generic work folders';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder (
                    id BLOB NOT NULL PRIMARY KEY,
                    workspace_id BLOB NOT NULL,
                    owner_user_id BLOB DEFAULT NULL,
                    parent_id BLOB DEFAULT NULL,
                    type VARCHAR(32) NOT NULL,
                    name VARCHAR(255) NOT NULL,
                    summary CLOB DEFAULT NULL,
                    client_website VARCHAR(255) DEFAULT NULL,
                    client_industry VARCHAR(255) DEFAULT NULL,
                    client_primary_need CLOB DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    FOREIGN KEY (owner_user_id) REFERENCES user (id) ON DELETE SET NULL,
                    FOREIGN KEY (parent_id) REFERENCES work_folder (id) ON DELETE SET NULL
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORKSPACE_TYPE ON work_folder (workspace_id, type)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORKSPACE_STATUS ON work_folder (workspace_id, status)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_WORKSPACE_NAME ON work_folder (workspace_id, name)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_PARENT ON work_folder (parent_id)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_OWNER ON work_folder (owner_user_id)');
        }

        if (!$schema->hasTable('work_folder_item')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder_item (
                    id BLOB NOT NULL PRIMARY KEY,
                    folder_id BLOB NOT NULL,
                    user_id BLOB DEFAULT NULL,
                    type VARCHAR(32) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    body CLOB DEFAULT NULL,
                    is_done BOOLEAN DEFAULT 0 NOT NULL,
                    due_at DATETIME DEFAULT NULL,
                    metadata CLOB DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_ITEM_FOLDER_TYPE ON work_folder_item (folder_id, type)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_ITEM_FOLDER ON work_folder_item (folder_id)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_ITEM_USER ON work_folder_item (user_id)');
        }

        if (!$schema->hasTable('work_folder_link')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder_link (
                    id BLOB NOT NULL PRIMARY KEY,
                    folder_id BLOB NOT NULL,
                    user_id BLOB DEFAULT NULL,
                    type VARCHAR(32) NOT NULL,
                    resource_id BLOB NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    metadata CLOB DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_LINK_FOLDER_TYPE ON work_folder_link (folder_id, type)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_LINK_FOLDER ON work_folder_link (folder_id)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_LINK_RESOURCE ON work_folder_link (resource_id)');
            $this->addSql('CREATE INDEX IDX_WORK_FOLDER_LINK_USER ON work_folder_link (user_id)');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_link')) {
            $this->addSql('DROP TABLE work_folder_link');
        }

        if ($schema->hasTable('work_folder_item')) {
            $this->addSql('DROP TABLE work_folder_item');
        }

        if ($schema->hasTable('work_folder')) {
            $this->addSql('DROP TABLE work_folder');
        }
    }
}
