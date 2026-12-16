<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Projets », lot 10: the folder « works » were never reachable (no route since the tasks replaced them); their
 * table goes with their code.
 */
final class Version46890 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the never-used work folder works.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('work_folder_work')) {
            $this->addSql('DROP TABLE work_folder_work');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
