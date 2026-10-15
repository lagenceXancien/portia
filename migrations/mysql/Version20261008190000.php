<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Avatawork: a workspace's connector can be opened to some Agents only
 * (k05). Timestamp-named so that it runs after the 5.1 migrations that
 * create mcp_connector, release-named ones running first.
 */
final class Version20261008190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let a workspace connector be opened to some Agents only.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('mcp_connector') && !$schema->getTable('mcp_connector')->hasColumn('agent_ids')) {
            $this->addSql('ALTER TABLE mcp_connector ADD agent_ids JSON DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('mcp_connector') && $schema->getTable('mcp_connector')->hasColumn('agent_ids')) {
            $this->addSql('ALTER TABLE mcp_connector DROP agent_ids');
        }
    }
}
