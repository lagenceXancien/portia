<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            . "id BINARY(16) NOT NULL, "
            . "workspace_id BINARY(16) NOT NULL, "
            // The person may be erased while the count stays meaningful.
            . "user_id BINARY(16) DEFAULT NULL, "
            . "toolkit VARCHAR(64) NOT NULL, "
            // `action` is a keyword Doctrine quotes; the column is named around it.
            . "action_slug VARCHAR(128) NOT NULL, "
            . "succeeded TINYINT(1) NOT NULL, "
            . "duration_ms INT NOT NULL, "
            . "created_at DATETIME NOT NULL, "
            . "PRIMARY KEY(id), "
            // The daily ceiling counts on exactly this pair.
            . "INDEX IDX_COMPOSIO_EXECUTION_WINDOW(workspace_id,created_at), "
            . "CONSTRAINT FK_COMPOSIO_EXECUTION_WORKSPACE FOREIGN KEY(workspace_id) "
            . "REFERENCES workspace(id) ON DELETE CASCADE, "
            . "CONSTRAINT FK_COMPOSIO_EXECUTION_USER FOREIGN KEY(user_id) "
            . "REFERENCES user(id) ON DELETE SET NULL"
            . ") DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB"
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('composio_execution')) {
            $this->addSql('DROP TABLE composio_execution');
        }
    }
}
