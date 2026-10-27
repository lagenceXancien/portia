<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** AX Brain et SharePoint, lot 7 : quand une liaison a été suivie pour la dernière fois. */
final class Version46860 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Suivi des changements SharePoint sur les liaisons.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('sharepoint_binding') && !$schema->getTable('sharepoint_binding')->hasColumn('last_followed_at')) {
            $this->addSql('ALTER TABLE sharepoint_binding ADD last_followed_at DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('sharepoint_binding') && $schema->getTable('sharepoint_binding')->hasColumn('last_followed_at')) {
            $this->addSql('ALTER TABLE sharepoint_binding DROP last_followed_at');
        }
    }
}
