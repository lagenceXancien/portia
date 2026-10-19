<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260923050450 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Connectors: MCP servers, per-user connections, their tools and OAuth sign-in state';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            CREATE TABLE mcp_connection (state VARCHAR(16) NOT NULL, status SMALLINT NOT NULL, connected_at DATETIME DEFAULT NULL, tools_synced_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, handle VARCHAR(10) NOT NULL, credential_encrypted LONGTEXT DEFAULT NULL, state_message VARCHAR(512) DEFAULT NULL, session_id VARCHAR(512) DEFAULT NULL, sync_attempts SMALLINT NOT NULL, connector_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_5CD48323918020D9 (handle), INDEX IDX_5CD483234D085745 (connector_id), INDEX IDX_5CD4832382D40A1F (workspace_id), INDEX IDX_5CD48323A76ED395 (user_id), INDEX IDX_5CD4832382D40A1FA76ED395 (workspace_id, user_id), INDEX IDX_5CD48323A393D2FB2C9E61E2 (state, tools_synced_at), UNIQUE INDEX UNIQ_5CD483234D08574582D40A1FA76ED395 (connector_id, workspace_id, user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE mcp_connector (scope VARCHAR(16) NOT NULL, transport VARCHAR(32) NOT NULL, auth_mode VARCHAR(32) NOT NULL, oauth_client_mode VARCHAR(16) DEFAULT NULL, status SMALLINT NOT NULL, origin VARCHAR(16) NOT NULL, protocol_era VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, slug VARCHAR(64) DEFAULT NULL, name VARCHAR(128) NOT NULL, description LONGTEXT DEFAULT NULL, icon_url VARCHAR(512) DEFAULT NULL, server_url VARCHAR(2048) NOT NULL, oauth_client_id VARCHAR(255) DEFAULT NULL, oauth_client_secret_encrypted LONGTEXT DEFAULT NULL, header_specs JSON NOT NULL, shared_credential_encrypted LONGTEXT DEFAULT NULL, max_tools SMALLINT DEFAULT NULL, protocol_version VARCHAR(32) DEFAULT NULL, workspace_id BINARY(16) DEFAULT NULL, created_by_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_5DDF9CAC989D9B62 (slug), INDEX IDX_5DDF9CAC82D40A1F (workspace_id), INDEX IDX_5DDF9CACB03A8386 (created_by_id), INDEX IDX_5DDF9CACAF55D37B00651C (scope, status), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE mcp_oauth_client (client_secret_expires_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, issuer VARCHAR(512) NOT NULL, issuer_hash CHAR(64) NOT NULL, redirect_uri VARCHAR(512) NOT NULL, client_id VARCHAR(255) DEFAULT NULL, client_secret_encrypted LONGTEXT DEFAULT NULL, UNIQUE INDEX UNIQ_9DC01B32A5256D18 (issuer_hash), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE mcp_oauth_state (expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, state CHAR(64) NOT NULL, code_verifier_encrypted LONGTEXT DEFAULT NULL, context JSON NOT NULL, connection_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_2253AE05A393D2FB (state), INDEX IDX_2253AE05DD03F01 (connection_id), INDEX IDX_2253AE05F9D83E2 (expires_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE mcp_tool (tool_group VARCHAR(16) NOT NULL, permission VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, tool_key VARCHAR(64) NOT NULL, remote_name VARCHAR(255) NOT NULL, title VARCHAR(255) DEFAULT NULL, description LONGTEXT DEFAULT NULL, input_schema JSON DEFAULT NULL, output_schema JSON DEFAULT NULL, annotations JSON DEFAULT NULL, header_params JSON DEFAULT NULL, is_valid TINYINT(1) NOT NULL, invalid_reason VARCHAR(255) DEFAULT NULL, sort_order SMALLINT NOT NULL, connection_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_2444886D73193683 (tool_key), INDEX IDX_2444886DDD03F01 (connection_id), INDEX IDX_2444886DDD03F0145AFA4EA (connection_id, sort_order), UNIQUE INDEX UNIQ_2444886DDD03F01DBDAD2DF (connection_id, remote_name), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connection ADD CONSTRAINT FK_5CD483234D085745 FOREIGN KEY (connector_id) REFERENCES mcp_connector (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connection ADD CONSTRAINT FK_5CD4832382D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connection ADD CONSTRAINT FK_5CD48323A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector ADD CONSTRAINT FK_5DDF9CAC82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector ADD CONSTRAINT FK_5DDF9CACB03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_oauth_state ADD CONSTRAINT FK_2253AE05DD03F01 FOREIGN KEY (connection_id) REFERENCES mcp_connection (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_tool ADD CONSTRAINT FK_2444886DDD03F01 FOREIGN KEY (connection_id) REFERENCES mcp_connection (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connection DROP FOREIGN KEY FK_5CD483234D085745
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connection DROP FOREIGN KEY FK_5CD4832382D40A1F
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connection DROP FOREIGN KEY FK_5CD48323A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector DROP FOREIGN KEY FK_5DDF9CAC82D40A1F
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_connector DROP FOREIGN KEY FK_5DDF9CACB03A8386
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_oauth_state DROP FOREIGN KEY FK_2253AE05DD03F01
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE mcp_tool DROP FOREIGN KEY FK_2444886DDD03F01
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE mcp_connection
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE mcp_connector
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE mcp_oauth_client
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE mcp_oauth_state
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE mcp_tool
        SQL);
    }
}
