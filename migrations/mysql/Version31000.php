<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version31000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add PromptKit user templates and datasets';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE preset
                ADD scope VARCHAR(255) NOT NULL DEFAULT 'system',
                ADD settings JSON DEFAULT NULL,
                ADD default_model VARCHAR(255) DEFAULT NULL,
                ADD workspace_id BINARY(16) DEFAULT NULL,
                ADD user_id BINARY(16) DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_9B979B8D82D40A1F ON preset (workspace_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_9B979B8DA76ED395 ON preset (user_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_9B979B8D2CAF0140 ON preset (scope)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset ADD CONSTRAINT FK_9B979B8D82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset ADD CONSTRAINT FK_9B979B8DA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            UPDATE preset SET scope = 'system' WHERE scope IS NULL OR scope = ''
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE preset_data_unit (
                preset_id BINARY(16) NOT NULL,
                data_unit_id BINARY(16) NOT NULL,
                INDEX IDX_9912247840A63BD8 (preset_id),
                INDEX IDX_99122478E93268F8 (data_unit_id),
                PRIMARY KEY(preset_id, data_unit_id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset_data_unit ADD CONSTRAINT FK_9912247840A63BD8 FOREIGN KEY (preset_id) REFERENCES preset (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset_data_unit ADD CONSTRAINT FK_99122478E93268F8 FOREIGN KEY (data_unit_id) REFERENCES data_unit (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE preset_data_unit DROP FOREIGN KEY FK_9912247840A63BD8
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset_data_unit DROP FOREIGN KEY FK_99122478E93268F8
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE preset_data_unit
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE preset DROP FOREIGN KEY FK_9B979B8D82D40A1F
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset DROP FOREIGN KEY FK_9B979B8DA76ED395
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_9B979B8D82D40A1F ON preset
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_9B979B8DA76ED395 ON preset
        SQL);
        $this->addSql(<<<'SQL'
            DROP INDEX IDX_9B979B8D2CAF0140 ON preset
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE preset
                DROP scope,
                DROP settings,
                DROP default_model,
                DROP workspace_id,
                DROP user_id
        SQL);
    }
}
