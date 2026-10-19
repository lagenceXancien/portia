<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Our MCP module is gone (k06): the 5.1 connectors replace it. Its tables,
 * renamed aside by Version46710, go with it.
 */
final class Version46720 extends AbstractMigration
{
    public function getDescription(): string { return 'Drop the tables of our former MCP module (aw_mcp_*).'; }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) { return; }
        foreach (['aw_mcp_credential', 'aw_mcp_connection'] as $table) {
            if ($schema->hasTable($table)) {
                $schema->dropTable($table);
            }
        }
    }

    public function down(Schema $schema): void
    {
        // Not restored: the module that read these tables is gone.
    }
}
