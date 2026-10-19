<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44600 extends AbstractMigration
{
    private const INDEX_NAME = 'IDX_LIBRARY_ITEM_EXPIRES_AT';

    public function getDescription(): string
    {
        return 'Indexes temporary library item expiry for predictable incognito chat purges.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('library_item')) {
            return;
        }

        $table = $schema->getTable('library_item');
        if (!$table->hasColumn('expires_at') || $table->hasIndex(self::INDEX_NAME)) {
            return;
        }

        $this->addSql(
            'CREATE INDEX ' . self::INDEX_NAME . ' ON library_item (expires_at)'
        );
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('library_item')) {
            return;
        }

        $table = $schema->getTable('library_item');
        if ($table->hasIndex(self::INDEX_NAME)) {
            $this->addSql(
                'DROP INDEX ' . self::INDEX_NAME . ' ON library_item'
            );
        }
    }
}
