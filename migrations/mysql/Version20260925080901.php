<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260925080901 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            CREATE TABLE mcp_view (context_updated_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, remote_name VARCHAR(255) NOT NULL, ui_resource_uri VARCHAR(512) DEFAULT NULL, arguments JSON NOT NULL, result JSON NOT NULL, model_context JSON DEFAULT NULL, conversation_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, connection_id BINARY(16) NOT NULL, INDEX IDX_FA4A1D329AC0396 (conversation_id), INDEX IDX_FA4A1D32A76ED395 (user_id), INDEX IDX_FA4A1D32DD03F01 (connection_id), INDEX IDX_FA4A1D329AC0396CEB9926A (conversation_id, context_updated_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_view ADD CONSTRAINT FK_FA4A1D329AC0396 FOREIGN KEY (conversation_id) REFERENCES library_item (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_view ADD CONSTRAINT FK_FA4A1D32A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_view ADD CONSTRAINT FK_FA4A1D32DD03F01 FOREIGN KEY (connection_id) REFERENCES mcp_connection (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_tool ADD visibility JSON DEFAULT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_view DROP FOREIGN KEY FK_FA4A1D329AC0396
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_view DROP FOREIGN KEY FK_FA4A1D32A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_view DROP FOREIGN KEY FK_FA4A1D32DD03F01
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE mcp_view
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_tool DROP visibility
        SQL);
    }
}
