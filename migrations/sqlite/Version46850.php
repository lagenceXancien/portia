<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 3 of « Projets » (18/11): a project's notes have two kinds, a note and an AI output. The old « task » kind,
 * kept from before the folders had real tasks, reads as a note: its text stays, under « À savoir ».
 */
final class Version46850 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Turns the old task items of work folders into notes.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('work_folder_item')) {
            return;
        }

        $this->addSql("UPDATE work_folder_item SET type = 'note' WHERE type = 'task'");
    }

    public function down(Schema $schema): void
    {
        // Intentionally left blank: converted items cannot be told from native notes after migration.
    }
}
