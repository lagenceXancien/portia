<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Lets a saved memory recognise itself, so the same fact is not stored twice.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('library_item')) {
            return;
        }

        $table = $schema->getTable('library_item');

        if (!$table->hasColumn('memory_hash')) {
            $this->addSql('ALTER TABLE library_item ADD COLUMN memory_hash VARCHAR(64) DEFAULT NULL');
            $this->addSql(
                'CREATE INDEX IDX_LIBRARY_ITEM_MEMORY_HASH ON library_item (memory_hash)'
            );
        }

        if (!$table->hasColumn('memory_indexed_hash')) {
            $this->addSql(
                'ALTER TABLE library_item ADD COLUMN memory_indexed_hash VARCHAR(64) DEFAULT NULL'
            );
        }

        // Un souvenir est desormais strictement personnel. Ceux qui avaient ete
        // partages a l'espace de travail repassent en prive : le modele ne doit
        // plus voir les souvenirs des collegues. 0 = Visibility::PRIVATE.
        $this->addSql(
            "UPDATE library_item SET visibility = 0 WHERE discr = 'memory' AND visibility <> 0"
        );
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('library_item')) {
            return;
        }

        $table = $schema->getTable('library_item');

        if ($table->hasColumn('memory_hash')) {
            $this->addSql('DROP INDEX IDX_LIBRARY_ITEM_MEMORY_HASH');
            $this->addSql('ALTER TABLE library_item DROP COLUMN memory_hash');
        }

        if ($table->hasColumn('memory_indexed_hash')) {
            $this->addSql('ALTER TABLE library_item DROP COLUMN memory_indexed_hash');
        }
    }
}
