<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    owner_user_id BINARY(16) DEFAULT NULL,
                    parent_id BINARY(16) DEFAULT NULL,
                    type VARCHAR(32) NOT NULL,
                    name VARCHAR(255) NOT NULL,
                    summary LONGTEXT DEFAULT NULL,
                    client_website VARCHAR(255) DEFAULT NULL,
                    client_industry VARCHAR(255) DEFAULT NULL,
                    client_primary_need LONGTEXT DEFAULT NULL,
                    status VARCHAR(32) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_WORK_FOLDER_WORKSPACE_TYPE (workspace_id, type),
                    INDEX IDX_WORK_FOLDER_WORKSPACE_STATUS (workspace_id, status),
                    INDEX IDX_WORK_FOLDER_WORKSPACE_NAME (workspace_id, name),
                    INDEX IDX_WORK_FOLDER_PARENT (parent_id),
                    INDEX IDX_WORK_FOLDER_OWNER (owner_user_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE work_folder ADD CONSTRAINT FK_WORK_FOLDER_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE work_folder ADD CONSTRAINT FK_WORK_FOLDER_OWNER FOREIGN KEY (owner_user_id) REFERENCES user (id) ON DELETE SET NULL');
            $this->addSql('ALTER TABLE work_folder ADD CONSTRAINT FK_WORK_FOLDER_PARENT FOREIGN KEY (parent_id) REFERENCES work_folder (id) ON DELETE SET NULL');
        }

        if (!$schema->hasTable('work_folder_item')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder_item (
                    id BINARY(16) NOT NULL,
                    folder_id BINARY(16) NOT NULL,
                    user_id BINARY(16) DEFAULT NULL,
                    type VARCHAR(32) NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    body LONGTEXT DEFAULT NULL,
                    is_done TINYINT(1) DEFAULT 0 NOT NULL,
                    due_at DATETIME DEFAULT NULL,
                    metadata JSON DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_WORK_FOLDER_ITEM_FOLDER_TYPE (folder_id, type),
                    INDEX IDX_WORK_FOLDER_ITEM_FOLDER (folder_id),
                    INDEX IDX_WORK_FOLDER_ITEM_USER (user_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE work_folder_item ADD CONSTRAINT FK_WORK_FOLDER_ITEM_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE work_folder_item ADD CONSTRAINT FK_WORK_FOLDER_ITEM_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL');
        }

        if (!$schema->hasTable('work_folder_link')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE work_folder_link (
                    id BINARY(16) NOT NULL,
                    folder_id BINARY(16) NOT NULL,
                    user_id BINARY(16) DEFAULT NULL,
                    type VARCHAR(32) NOT NULL,
                    resource_id BINARY(16) NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    metadata JSON DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_WORK_FOLDER_LINK_FOLDER_TYPE (folder_id, type),
                    INDEX IDX_WORK_FOLDER_LINK_FOLDER (folder_id),
                    INDEX IDX_WORK_FOLDER_LINK_RESOURCE (resource_id),
                    INDEX IDX_WORK_FOLDER_LINK_USER (user_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE work_folder_link ADD CONSTRAINT FK_WORK_FOLDER_LINK_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE work_folder_link ADD CONSTRAINT FK_WORK_FOLDER_LINK_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_link')) {
            $this->addSql('ALTER TABLE work_folder_link DROP FOREIGN KEY FK_WORK_FOLDER_LINK_FOLDER');
            $this->addSql('ALTER TABLE work_folder_link DROP FOREIGN KEY FK_WORK_FOLDER_LINK_USER');
            $this->addSql('DROP TABLE work_folder_link');
        }

        if ($schema->hasTable('work_folder_item')) {
            $this->addSql('ALTER TABLE work_folder_item DROP FOREIGN KEY FK_WORK_FOLDER_ITEM_FOLDER');
            $this->addSql('ALTER TABLE work_folder_item DROP FOREIGN KEY FK_WORK_FOLDER_ITEM_USER');
            $this->addSql('DROP TABLE work_folder_item');
        }

        if ($schema->hasTable('work_folder')) {
            $this->addSql('ALTER TABLE work_folder DROP FOREIGN KEY FK_WORK_FOLDER_WORKSPACE');
            $this->addSql('ALTER TABLE work_folder DROP FOREIGN KEY FK_WORK_FOLDER_OWNER');
            $this->addSql('ALTER TABLE work_folder DROP FOREIGN KEY FK_WORK_FOLDER_PARENT');
            $this->addSql('DROP TABLE work_folder');
        }
    }
}
