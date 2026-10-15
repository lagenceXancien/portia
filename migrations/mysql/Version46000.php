<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            . "id BINARY(16) NOT NULL, "
            . "workspace_id BINARY(16) NOT NULL, "
            . "user_id BINARY(16) NOT NULL, "
            . "toolkit VARCHAR(64) NOT NULL, "
            // Composio account ids are case-sensitive opaque strings; the
            // default collation would treat two distinct accounts as one.
            . "connected_account_id VARCHAR(64) COLLATE utf8mb4_bin DEFAULT NULL, "
            . "state VARCHAR(16) NOT NULL, "
            . "created_at DATETIME NOT NULL, "
            . "updated_at DATETIME NOT NULL, "
            . "PRIMARY KEY(id), "
            . "UNIQUE INDEX UNIQ_COMPOSIO_CONNECTION(workspace_id,user_id,toolkit), "
            . "INDEX IDX_COMPOSIO_CONNECTION_USER(user_id), "
            . "CONSTRAINT FK_COMPOSIO_CONNECTION_WORKSPACE FOREIGN KEY(workspace_id) "
            . "REFERENCES workspace(id) ON DELETE CASCADE, "
            . "CONSTRAINT FK_COMPOSIO_CONNECTION_USER FOREIGN KEY(user_id) "
            . "REFERENCES user(id) ON DELETE CASCADE"
            . ") DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB"
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('composio_connection')) {
            $this->addSql('DROP TABLE composio_connection');
        }
    }
}
