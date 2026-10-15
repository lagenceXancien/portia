<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46730 extends AbstractMigration
{
    public function getDescription(): string { return 'Remember what a person decided for each Composio action (k07).'; }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('composio_connection') && !$schema->getTable('composio_connection')->hasColumn('permissions')) {
            $this->addSql('ALTER TABLE composio_connection ADD permissions JSON DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('composio_connection') && $schema->getTable('composio_connection')->hasColumn('permissions')) {
            $this->addSql('ALTER TABLE composio_connection DROP COLUMN permissions');
        }
    }
}
