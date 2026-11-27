<?php

declare(strict_types=1);

namespace Migrations\MySql;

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

        $this->addSql("CREATE TABLE library_item_favorite (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            user_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            library_item_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            workspace_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            UNIQUE INDEX UNIQ_LIBRARY_ITEM_FAVORITE_USER_ITEM (user_id, library_item_id),
            INDEX IDX_LIBRARY_ITEM_FAVORITE_FEED (user_id, workspace_id, created_at),
            INDEX IDX_LIBRARY_ITEM_FAVORITE_ITEM (library_item_id),
            INDEX IDX_LIBRARY_ITEM_FAVORITE_WORKSPACE (workspace_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql(
            'ALTER TABLE library_item_favorite '
            . 'ADD CONSTRAINT FK_LIBRARY_ITEM_FAVORITE_USER '
            . 'FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE'
        );
        $this->addSql(
            'ALTER TABLE library_item_favorite '
            . 'ADD CONSTRAINT FK_LIBRARY_ITEM_FAVORITE_ITEM '
            . 'FOREIGN KEY (library_item_id) REFERENCES library_item (id) ON DELETE CASCADE'
        );
        $this->addSql(
            'ALTER TABLE library_item_favorite '
            . 'ADD CONSTRAINT FK_LIBRARY_ITEM_FAVORITE_WORKSPACE '
            . 'FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('library_item_favorite')) {
            $this->addSql('DROP TABLE library_item_favorite');
        }
    }
}
