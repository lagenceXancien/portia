<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version47140 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the personal favorites of the media studios: one star per member and library item.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('library_item_favorite')) {
            return;
        }

        $this->addSql('CREATE TABLE library_item_favorite (
            id BLOB NOT NULL,
            user_id BLOB NOT NULL,
            library_item_id BLOB NOT NULL,
            workspace_id BLOB NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY(id),
            FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
            FOREIGN KEY (library_item_id) REFERENCES library_item (id) ON DELETE CASCADE,
            FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
        )');
        $this->addSql(
            'CREATE UNIQUE INDEX UNIQ_LIBRARY_ITEM_FAVORITE_USER_ITEM '
            . 'ON library_item_favorite (user_id, library_item_id)'
        );
        $this->addSql(
            'CREATE INDEX IDX_LIBRARY_ITEM_FAVORITE_FEED '
            . 'ON library_item_favorite (user_id, workspace_id, created_at)'
        );
        $this->addSql('CREATE INDEX IDX_LIBRARY_ITEM_FAVORITE_ITEM ON library_item_favorite (library_item_id)');
        $this->addSql('CREATE INDEX IDX_LIBRARY_ITEM_FAVORITE_WORKSPACE ON library_item_favorite (workspace_id)');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('library_item_favorite')) {
            $this->addSql('DROP TABLE library_item_favorite');
        }
    }
}
