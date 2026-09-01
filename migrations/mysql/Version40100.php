<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add persistent conversation pinning fields';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('library_item');

        if (!$table->hasColumn('is_pinned')) {
            $this->addSql(<<<'SQL'
                ALTER TABLE library_item
                    ADD is_pinned TINYINT(1) DEFAULT 0 NOT NULL
            SQL);
        }

        if (!$table->hasColumn('pinned_at')) {
            $this->addSql(<<<'SQL'
                ALTER TABLE library_item
                    ADD pinned_at DATETIME DEFAULT NULL
            SQL);
        }

        if (!$table->hasIndex('IDX_LIBRARY_ITEM_IS_PINNED')) {
            $this->addSql(<<<'SQL'
                CREATE INDEX IDX_LIBRARY_ITEM_IS_PINNED ON library_item (is_pinned)
            SQL);
        }

        if (!$table->hasIndex('IDX_LIBRARY_ITEM_PINNED_AT')) {
            $this->addSql(<<<'SQL'
                CREATE INDEX IDX_LIBRARY_ITEM_PINNED_AT ON library_item (pinned_at)
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('library_item');

        if ($table->hasIndex('IDX_LIBRARY_ITEM_IS_PINNED')) {
            $this->addSql(<<<'SQL'
                DROP INDEX IDX_LIBRARY_ITEM_IS_PINNED ON library_item
            SQL);
        }

        if ($table->hasIndex('IDX_LIBRARY_ITEM_PINNED_AT')) {
            $this->addSql(<<<'SQL'
                DROP INDEX IDX_LIBRARY_ITEM_PINNED_AT ON library_item
            SQL);
        }

        if ($table->hasColumn('is_pinned')) {
            $this->addSql(<<<'SQL'
                ALTER TABLE library_item
                    DROP COLUMN is_pinned
            SQL);
        }

        if ($table->hasColumn('pinned_at')) {
            $this->addSql(<<<'SQL'
                ALTER TABLE library_item
                    DROP COLUMN pinned_at
            SQL);
        }
    }
}
