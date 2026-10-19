<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Upstream 5.1 creates its own mcp_connection table. Ours moves aside first:
 * release-named migrations run before timestamped ones (MigrationComparator).
 */
final class Version46710 extends AbstractMigration
{
    public function getDescription(): string { return 'Rename our MCP tables to aw_mcp_* to make room for the 5.1 connectors.'; }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) { return; }
        // Only our table carries BYOK columns; the 5.1 one has none.
        if ($schema->hasTable('mcp_credential') && $schema->hasTable('mcp_connection')
            && $schema->getTable('mcp_connection')->hasColumn('secret_ciphertext')
            && !$schema->hasTable('aw_mcp_connection')) {
            $this->addSql('ALTER TABLE mcp_connection RENAME TO aw_mcp_connection');
            $this->addSql('ALTER TABLE mcp_credential RENAME TO aw_mcp_credential');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) { return; }
        if ($schema->hasTable('aw_mcp_connection') && !$schema->hasTable('mcp_connection')) {
            $this->addSql('ALTER TABLE aw_mcp_connection RENAME TO mcp_connection');
            $this->addSql('ALTER TABLE aw_mcp_credential RENAME TO mcp_credential');
        }
    }
}
