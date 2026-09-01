<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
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
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('visual_studio_project')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE visual_studio_project (
                id BLOB NOT NULL PRIMARY KEY,
                workspace_id BLOB NOT NULL,
                user_id BLOB NOT NULL,
                title VARCHAR(255) NOT NULL,
                flow CLOB NOT NULL,
                metadata CLOB DEFAULT NULL,
                schema_version INTEGER DEFAULT 1 NOT NULL,
                status VARCHAR(32) DEFAULT 'active' NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
            )
        SQL);

        $this->addSql('CREATE INDEX IDX_VISUAL_STUDIO_PROJECT_WORKSPACE_USER_UPDATED ON visual_studio_project (workspace_id, user_id, updated_at)');
        $this->addSql('CREATE INDEX IDX_VISUAL_STUDIO_PROJECT_WORKSPACE_STATUS ON visual_studio_project (workspace_id, status)');
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('visual_studio_project')) {
            $this->addSql('DROP TABLE visual_studio_project');
        }
    }
}
