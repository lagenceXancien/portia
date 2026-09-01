<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add Visual Studio projects';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('visual_studio_project')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE visual_studio_project (
                id BINARY(16) NOT NULL,
                workspace_id BINARY(16) NOT NULL,
                user_id BINARY(16) NOT NULL,
                title VARCHAR(255) NOT NULL,
                flow JSON NOT NULL,
                metadata JSON DEFAULT NULL,
                schema_version INT DEFAULT 1 NOT NULL,
                status VARCHAR(32) DEFAULT 'active' NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                INDEX IDX_VISUAL_STUDIO_PROJECT_WORKSPACE_USER_UPDATED (workspace_id, user_id, updated_at),
                INDEX IDX_VISUAL_STUDIO_PROJECT_WORKSPACE_STATUS (workspace_id, status),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql('ALTER TABLE visual_studio_project ADD CONSTRAINT FK_VISUAL_STUDIO_PROJECT_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE visual_studio_project ADD CONSTRAINT FK_VISUAL_STUDIO_PROJECT_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('visual_studio_project')) {
            return;
        }

        $this->addSql('ALTER TABLE visual_studio_project DROP FOREIGN KEY FK_VISUAL_STUDIO_PROJECT_WORKSPACE');
        $this->addSql('ALTER TABLE visual_studio_project DROP FOREIGN KEY FK_VISUAL_STUDIO_PROJECT_USER');
        $this->addSql('DROP TABLE visual_studio_project');
    }
}
