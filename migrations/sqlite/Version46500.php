<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stores the fields a PromptKit output template asks for.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('preset_output_template')) {
            return;
        }

        $table = $schema->getTable('preset_output_template');

        // Nullable on purpose: existing templates have never been analysed,
        // which is not the same as asking for no field at all.
        if (!$table->hasColumn('inventory')) {
            $this->addSql(
                'ALTER TABLE preset_output_template ADD COLUMN inventory CLOB DEFAULT NULL'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('preset_output_template')) {
            return;
        }

        $table = $schema->getTable('preset_output_template');

        if ($table->hasColumn('inventory')) {
            $this->addSql(
                'ALTER TABLE preset_output_template DROP COLUMN inventory'
            );
        }
    }
}
