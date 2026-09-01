<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
                is_default BOOLEAN DEFAULT 0 NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME DEFAULT NULL,
                id BLOB NOT NULL PRIMARY KEY,
                preset_id BLOB NOT NULL,
                file_id BLOB NOT NULL,
                FOREIGN KEY (preset_id) REFERENCES preset (id) ON DELETE CASCADE,
                FOREIGN KEY (file_id) REFERENCES file (id) ON DELETE CASCADE
            )
        SQL);

        $this->addSql('CREATE INDEX IDX_PRESET_OUTPUT_TEMPLATE_PRESET ON preset_output_template (preset_id)');
        $this->addSql('CREATE INDEX IDX_PRESET_OUTPUT_TEMPLATE_FILE ON preset_output_template (file_id)');
        $this->addSql('CREATE INDEX IDX_PRESET_OUTPUT_TEMPLATE_DEFAULT ON preset_output_template (is_default)');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('preset_output_template')) {
            return;
        }

        $this->addSql('DROP TABLE preset_output_template');
    }
}
