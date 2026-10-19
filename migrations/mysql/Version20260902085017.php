<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260902085017 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Image/video preset settings and community sharing';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item ADD is_community TINYINT(1) DEFAULT 0 NOT NULL, ADD community_shared_at DATETIME DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_B9D4EF73518E43004AD26064 ON library_item (visibility, discr)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_B9D4EF731C982D5C4AD260644B0256A2 ON library_item (is_community, discr, community_shared_at)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset ADD preview_file_id BINARY(16) DEFAULT NULL, ADD hover_file_id BINARY(16) DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset ADD CONSTRAINT FK_2C5FE4328116D17 FOREIGN KEY (preview_file_id) REFERENCES file (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset ADD CONSTRAINT FK_2C5FE4327CEF4767 FOREIGN KEY (hover_file_id) REFERENCES file (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_2C5FE4328116D17 ON preset (preview_file_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_2C5FE4327CEF4767 ON preset (hover_file_id)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_B9D4EF73518E43004AD26064 ON library_item
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_B9D4EF731C982D5C4AD260644B0256A2 ON library_item
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item DROP is_community, DROP community_shared_at
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset DROP FOREIGN KEY FK_2C5FE4328116D17
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset DROP FOREIGN KEY FK_2C5FE4327CEF4767
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_2C5FE4328116D17 ON preset
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_2C5FE4327CEF4767 ON preset
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset DROP preview_file_id, DROP hover_file_id
        SQL);
    }
}
