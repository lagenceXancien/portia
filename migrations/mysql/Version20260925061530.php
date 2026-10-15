<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260925061530 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_5CD48323A393D2FB2C9E61E2 ON mcp_connection
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connection ADD tools_refresh_at DATETIME DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_5CD48323A393D2FBDA44B40D ON mcp_connection (state, tools_refresh_at)
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_5CD48323A393D2FBDA44B40D ON mcp_connection
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connection DROP tools_refresh_at
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_5CD48323A393D2FB2C9E61E2 ON mcp_connection (state, tools_synced_at)
        SQL);
    }
}
