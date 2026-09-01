<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add native editor document persistence fields';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('library_item')) {
            return;
        }

        $table = $schema->getTable('library_item');

        if (!$table->hasColumn('editor_value')) {
            $this->addSql('ALTER TABLE library_item ADD editor_value CLOB DEFAULT NULL');
        }

        if (!$table->hasColumn('editor_version')) {
            $this->addSql('ALTER TABLE library_item ADD editor_version INTEGER DEFAULT 0 NOT NULL');
        }

        if (!$table->hasColumn('editor_updated_at')) {
            $this->addSql('ALTER TABLE library_item ADD editor_updated_at DATETIME DEFAULT NULL');
        }

        if (!$table->hasColumn('editor_review_state')) {
            $this->addSql('ALTER TABLE library_item ADD editor_review_state CLOB DEFAULT NULL');
        }

        if (!$table->hasColumn('editor_review_version')) {
            $this->addSql('ALTER TABLE library_item ADD editor_review_version INTEGER DEFAULT 0 NOT NULL');
        }

        if (!$table->hasColumn('editor_review_updated_at')) {
            $this->addSql('ALTER TABLE library_item ADD editor_review_updated_at DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('library_item')) {
            return;
        }

        $table = $schema->getTable('library_item');

        foreach ([
            'editor_review_updated_at',
            'editor_review_version',
            'editor_review_state',
            'editor_updated_at',
            'editor_version',
            'editor_value',
        ] as $column) {
            if ($table->hasColumn($column)) {
                $this->addSql('ALTER TABLE library_item DROP COLUMN ' . $column);
            }
        }
    }
}
