<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add PromptKit preset output templates';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('preset_output_template')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE preset_output_template (
                title VARCHAR(255) NOT NULL,
                format VARCHAR(16) NOT NULL,
                is_default TINYINT(1) DEFAULT 0 NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                id BINARY(16) NOT NULL,
                preset_id BINARY(16) NOT NULL,
                file_id BINARY(16) NOT NULL,
                INDEX IDX_PRESET_OUTPUT_TEMPLATE_PRESET (preset_id),
                INDEX IDX_PRESET_OUTPUT_TEMPLATE_FILE (file_id),
                INDEX IDX_PRESET_OUTPUT_TEMPLATE_DEFAULT (is_default),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE preset_output_template
                ADD CONSTRAINT FK_PRESET_OUTPUT_TEMPLATE_PRESET FOREIGN KEY (preset_id) REFERENCES preset (id) ON DELETE CASCADE
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE preset_output_template
                ADD CONSTRAINT FK_PRESET_OUTPUT_TEMPLATE_FILE FOREIGN KEY (file_id) REFERENCES file (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('preset_output_template')) {
            return;
        }

        $this->addSql(<<<'SQL'
            ALTER TABLE preset_output_template DROP FOREIGN KEY FK_PRESET_OUTPUT_TEMPLATE_PRESET
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE preset_output_template DROP FOREIGN KEY FK_PRESET_OUTPUT_TEMPLATE_FILE
        SQL);

        $this->addSql(<<<'SQL'
            DROP TABLE preset_output_template
        SQL);
    }
}
