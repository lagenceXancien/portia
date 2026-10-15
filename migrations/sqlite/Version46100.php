<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Records Composio actions so they can be counted and, later, priced.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('composio_execution')) {
            return;
        }

        $this->addSql(
            "CREATE TABLE composio_execution ("
            . "id BLOB NOT NULL PRIMARY KEY, "
            . "workspace_id BLOB NOT NULL, "
            . "user_id BLOB DEFAULT NULL, "
            . "toolkit VARCHAR(64) NOT NULL, "
            . "action_slug VARCHAR(128) NOT NULL, "
            . "succeeded BOOLEAN NOT NULL, "
            . "duration_ms INTEGER NOT NULL, "
            . "created_at DATETIME NOT NULL, "
            . "CONSTRAINT FK_COMPOSIO_EXECUTION_WORKSPACE FOREIGN KEY(workspace_id) "
            . "REFERENCES workspace(id) ON DELETE CASCADE, "
            . "CONSTRAINT FK_COMPOSIO_EXECUTION_USER FOREIGN KEY(user_id) "
            . "REFERENCES user(id) ON DELETE SET NULL"
            . ")"
        );
        $this->addSql(
            'CREATE INDEX IDX_COMPOSIO_EXECUTION_WINDOW '
            . 'ON composio_execution(workspace_id,created_at)'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('composio_execution')) {
            $this->addSql('DROP TABLE composio_execution');
        }
    }
}
