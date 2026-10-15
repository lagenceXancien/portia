<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds per-person Composio toolkit connections. No credential is stored locally.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('composio_connection')) {
            return;
        }

        $this->addSql(
            "CREATE TABLE composio_connection ("
            . "id BLOB NOT NULL PRIMARY KEY, "
            . "workspace_id BLOB NOT NULL, "
            . "user_id BLOB NOT NULL, "
            . "toolkit VARCHAR(64) NOT NULL, "
            . "connected_account_id VARCHAR(64) DEFAULT NULL, "
            . "state VARCHAR(16) NOT NULL, "
            . "created_at DATETIME NOT NULL, "
            . "updated_at DATETIME NOT NULL, "
            . "CONSTRAINT FK_COMPOSIO_CONNECTION_WORKSPACE FOREIGN KEY(workspace_id) "
            . "REFERENCES workspace(id) ON DELETE CASCADE, "
            . "CONSTRAINT FK_COMPOSIO_CONNECTION_USER FOREIGN KEY(user_id) "
            . "REFERENCES user(id) ON DELETE CASCADE"
            . ")"
        );
        $this->addSql(
            'CREATE UNIQUE INDEX UNIQ_COMPOSIO_CONNECTION '
            . 'ON composio_connection(workspace_id,user_id,toolkit)'
        );
        $this->addSql(
            'CREATE INDEX IDX_COMPOSIO_CONNECTION_USER ON composio_connection(user_id)'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('composio_connection')) {
            $this->addSql('DROP TABLE composio_connection');
        }
    }
}
