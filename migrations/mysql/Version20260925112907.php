<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260925112907 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector ADD verification SMALLINT DEFAULT 0 NOT NULL, ADD tagline VARCHAR(160) DEFAULT NULL, ADD publisher_name VARCHAR(128) DEFAULT NULL, ADD publisher_url VARCHAR(512) DEFAULT NULL, ADD links JSON NOT NULL, ADD tool_preview JSON NOT NULL, ADD category_id BINARY(16) DEFAULT NULL, DROP origin
        SQL);
        // JSON columns take no literal default, so give existing connectors
        // the empty list the entity itself writes.
        $this->addSql(<<<'SQL'
            UPDATE mcp_connector SET links = JSON_ARRAY(), tool_preview = JSON_ARRAY()
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector ADD CONSTRAINT FK_5DDF9CAC12469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_5DDF9CAC12469DE2 ON mcp_connector (category_id)
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector DROP FOREIGN KEY FK_5DDF9CAC12469DE2
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_5DDF9CAC12469DE2 ON mcp_connector
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector ADD origin VARCHAR(16) DEFAULT 'manual' NOT NULL, DROP verification, DROP tagline, DROP publisher_name, DROP publisher_url, DROP links, DROP tool_preview, DROP category_id
        SQL);
    }
}
