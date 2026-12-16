<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 1 of « Projets » (18/11): the agency's client folders become projects. A former client at the top or in a
 * team is a Projet, and what was under it already reads as its folders.
 */
final class Version46840 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Converts client work folders to project folders.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder')) {
            return;
        }

        $this->addSql("UPDATE work_folder SET type = 'project' WHERE type = 'client'");
    }

    public function down(Schema $schema): void
    {
        // Intentionally left blank: converted folders cannot be told from native projects after migration.
    }
}
