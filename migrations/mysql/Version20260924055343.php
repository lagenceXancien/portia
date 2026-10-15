<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260924055343 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector DROP transport
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_oauth_client ADD token_endpoint_auth_method VARCHAR(32) NOT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector ADD transport VARCHAR(32) NOT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_oauth_client DROP token_endpoint_auth_method
        SQL);
    }
}
