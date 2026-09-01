<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version40000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            CREATE TABLE chatbot (status SMALLINT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, name VARCHAR(64) NOT NULL, secret_key VARCHAR(255) DEFAULT NULL, config JSON NOT NULL, workspace_id BINARY(16) DEFAULT NULL, user_id BINARY(16) DEFAULT NULL, INDEX IDX_7DC4B00482D40A1F (workspace_id), INDEX IDX_7DC4B004A76ED395 (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE chatbot_data_unit (chatbot_id BINARY(16) NOT NULL, data_unit_id BINARY(16) NOT NULL, INDEX IDX_18B4FE6D1984C580 (chatbot_id), INDEX IDX_18B4FE6D9CB626FC (data_unit_id), PRIMARY KEY(chatbot_id, data_unit_id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE chatbot_conversation (created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, title VARCHAR(255) DEFAULT NULL, used_credit_count NUMERIC(23, 11) DEFAULT NULL, chatbot_id BINARY(16) DEFAULT NULL, contact_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_764526E81984C580 (chatbot_id), INDEX IDX_764526E8E7A1254A (contact_id), INDEX IDX_764526E882D40A1F (workspace_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE chatbot_message (role VARCHAR(24) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, model VARCHAR(255) DEFAULT NULL, used_credit_count NUMERIC(23, 11) DEFAULT NULL, content LONGTEXT DEFAULT NULL, conversation_id BINARY(16) NOT NULL, contact_id BINARY(16) DEFAULT NULL, user_id BINARY(16) DEFAULT NULL, parent_id BINARY(16) DEFAULT NULL, INDEX IDX_EDF1E8849AC0396 (conversation_id), INDEX IDX_EDF1E884E7A1254A (contact_id), INDEX IDX_EDF1E884A76ED395 (user_id), INDEX IDX_EDF1E884727ACA70 (parent_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE company (created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, name VARCHAR(64) NOT NULL, PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE contact (country_code VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, external_created_at DATETIME DEFAULT NULL, last_seen_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, external_id VARCHAR(255) DEFAULT NULL, first_name VARCHAR(50) DEFAULT NULL, last_name VARCHAR(50) DEFAULT NULL, email VARCHAR(255) DEFAULT NULL, phone_number VARCHAR(30) DEFAULT NULL, language VARCHAR(5) DEFAULT NULL, ip VARCHAR(255) DEFAULT NULL, city_name VARCHAR(255) DEFAULT NULL, chatbot_id BINARY(16) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, company_id BINARY(16) DEFAULT NULL, INDEX IDX_4C62E6381984C580 (chatbot_id), INDEX IDX_4C62E63882D40A1F (workspace_id), INDEX IDX_4C62E638979B1AD6 (company_id), UNIQUE INDEX UNIQ_4C62E6381984C580E7927C74 (chatbot_id, email), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE message_file (message_id BINARY(16) NOT NULL, file_id BINARY(16) NOT NULL, INDEX IDX_250AADC9537A1329 (message_id), INDEX IDX_250AADC993CB796C (file_id), PRIMARY KEY(message_id, file_id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot ADD CONSTRAINT FK_7DC4B00482D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot ADD CONSTRAINT FK_7DC4B004A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_data_unit ADD CONSTRAINT FK_18B4FE6D1984C580 FOREIGN KEY (chatbot_id) REFERENCES chatbot (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_data_unit ADD CONSTRAINT FK_18B4FE6D9CB626FC FOREIGN KEY (data_unit_id) REFERENCES data_unit (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_conversation ADD CONSTRAINT FK_764526E81984C580 FOREIGN KEY (chatbot_id) REFERENCES chatbot (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_conversation ADD CONSTRAINT FK_764526E8E7A1254A FOREIGN KEY (contact_id) REFERENCES contact (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_conversation ADD CONSTRAINT FK_764526E882D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_message ADD CONSTRAINT FK_EDF1E8849AC0396 FOREIGN KEY (conversation_id) REFERENCES chatbot_conversation (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_message ADD CONSTRAINT FK_EDF1E884E7A1254A FOREIGN KEY (contact_id) REFERENCES contact (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_message ADD CONSTRAINT FK_EDF1E884A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_message ADD CONSTRAINT FK_EDF1E884727ACA70 FOREIGN KEY (parent_id) REFERENCES chatbot_message (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE contact ADD CONSTRAINT FK_4C62E6381984C580 FOREIGN KEY (chatbot_id) REFERENCES chatbot (id) ON DELETE SET NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE contact ADD CONSTRAINT FK_4C62E63882D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE contact ADD CONSTRAINT FK_4C62E638979B1AD6 FOREIGN KEY (company_id) REFERENCES company (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE message_file ADD CONSTRAINT FK_250AADC9537A1329 FOREIGN KEY (message_id) REFERENCES message (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE message_file ADD CONSTRAINT FK_250AADC993CB796C FOREIGN KEY (file_id) REFERENCES file (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE data_unit ADD visibility SMALLINT DEFAULT NULL, ADD workspace_id BINARY(16) DEFAULT NULL, ADD user_id BINARY(16) DEFAULT NULL, DROP embedding
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE data_unit ADD CONSTRAINT FK_67F4C7B182D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE data_unit ADD CONSTRAINT FK_67F4C7B1A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_67F4C7B182D40A1F ON data_unit (workspace_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_67F4C7B1A76ED395 ON data_unit (user_id)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file DROP embedding
        SQL);

        // Migrate existing data before dropping the table
        $this->addSql(<<<'SQL'
            INSERT INTO message_file (message_id, file_id) SELECT id, file_id FROM message WHERE file_id IS NOT NULL
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE message DROP FOREIGN KEY FK_B6BD307F93CB796C
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_B6BD307F93CB796C ON message
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE message DROP file_id
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `order` ADD tax_lines JSON DEFAULT NULL
        SQL);


        // Migrate existing data: set workspace_id and user_id on data_unit from their associated assistants
        $this->addSql(<<<'SQL'
            UPDATE data_unit du
            INNER JOIN assistant_data_unit adu ON du.id = adu.data_unit_id
            INNER JOIN assistant a ON adu.assistant_id = a.id
            SET du.workspace_id = a.workspace_id, du.user_id = a.user_id, du.visibility = 0
            WHERE (a.workspace_id IS NOT NULL OR a.user_id IS NOT NULL)
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot DROP FOREIGN KEY FK_7DC4B00482D40A1F
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot DROP FOREIGN KEY FK_7DC4B004A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_data_unit DROP FOREIGN KEY FK_18B4FE6D1984C580
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_data_unit DROP FOREIGN KEY FK_18B4FE6D9CB626FC
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_conversation DROP FOREIGN KEY FK_764526E81984C580
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_conversation DROP FOREIGN KEY FK_764526E8E7A1254A
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_conversation DROP FOREIGN KEY FK_764526E882D40A1F
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_message DROP FOREIGN KEY FK_EDF1E8849AC0396
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_message DROP FOREIGN KEY FK_EDF1E884E7A1254A
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_message DROP FOREIGN KEY FK_EDF1E884A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE chatbot_message DROP FOREIGN KEY FK_EDF1E884727ACA70
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE contact DROP FOREIGN KEY FK_4C62E6381984C580
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE contact DROP FOREIGN KEY FK_4C62E63882D40A1F
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE contact DROP FOREIGN KEY FK_4C62E638979B1AD6
        SQL);

        // Migrate existing data before dropping the table
        $this->addSql(<<<'SQL'
            UPDATE message m INNER JOIN message_file mf ON m.id = mf.message_id SET m.file_id = mf.file_id
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE message_file DROP FOREIGN KEY FK_250AADC9537A1329
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE message_file DROP FOREIGN KEY FK_250AADC993CB796C
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE chatbot
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE chatbot_data_unit
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE chatbot_conversation
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE chatbot_message
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE company
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE contact
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE message_file
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE data_unit DROP FOREIGN KEY FK_67F4C7B182D40A1F
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE data_unit DROP FOREIGN KEY FK_67F4C7B1A76ED395
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_67F4C7B182D40A1F ON data_unit
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_67F4C7B1A76ED395 ON data_unit
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE data_unit ADD embedding JSON DEFAULT NULL, DROP visibility, DROP workspace_id, DROP user_id
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file ADD embedding JSON DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE message ADD file_id BINARY(16) DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE message ADD CONSTRAINT FK_B6BD307F93CB796C FOREIGN KEY (file_id) REFERENCES file (id) ON UPDATE NO ACTION ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_B6BD307F93CB796C ON message (file_id)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE `order` DROP tax_lines
        SQL);
    }
}
