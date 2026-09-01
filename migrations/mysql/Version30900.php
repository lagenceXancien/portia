<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version30900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add pinned_at to library_item for pinned conversations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item ADD pinned_at DATETIME DEFAULT NULL
        SQL);

        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_LIBRARY_ITEM_PINNED_AT ON library_item (pinned_at)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_LIBRARY_ITEM_PINNED_AT ON library_item
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE library_item DROP pinned_at
        SQL);
    }
}
