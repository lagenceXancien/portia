<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Our MCP module created its tables here; it is gone (k06), and Version46720
 * drops what it left. What stays is the OAuth transaction's `context`
 * column, which the sign-in code still maps.
 */
final class Version46680 extends AbstractMigration
{
    public function getDescription(): string { return 'Add a context to OAuth transactions (the MCP tables it also created are gone, k06).'; }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('oauth_transaction') && !$schema->getTable('oauth_transaction')->hasColumn('context')) {
            $schema->getTable('oauth_transaction')->addColumn('context', 'string', ['length' => 64, 'notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('oauth_transaction') && $schema->getTable('oauth_transaction')->hasColumn('context')) {
            $schema->getTable('oauth_transaction')->dropColumn('context');
        }
    }
}
