<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add assistant skills and assistant tool restrictions';
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('assistant')) {
            $assistant = $schema->getTable('assistant');
            if (!$assistant->hasColumn('allowed_tools')) {
                $this->addSql('ALTER TABLE assistant ADD COLUMN allowed_tools CLOB DEFAULT NULL');
            }
        }

        if (!$schema->hasTable('assistant_skill')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE assistant_skill (
                    id BLOB NOT NULL PRIMARY KEY,
                    assistant_id BLOB NOT NULL,
                    slug VARCHAR(120) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    description VARCHAR(500) DEFAULT NULL,
                    trigger_description CLOB DEFAULT NULL,
                    instructions CLOB DEFAULT NULL,
                    allowed_tools CLOB DEFAULT NULL,
                    activation_mode VARCHAR(24) NOT NULL,
                    status SMALLINT NOT NULL,
                    position NUMERIC(21, 20) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (assistant_id) REFERENCES assistant (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE UNIQUE INDEX UNIQ_ASSISTANT_SKILL_ASSISTANT_SLUG ON assistant_skill (assistant_id, slug)');
            $this->addSql('CREATE INDEX IDX_ASSISTANT_SKILL_ASSISTANT ON assistant_skill (assistant_id)');
            $this->addSql('CREATE INDEX IDX_ASSISTANT_SKILL_ASSISTANT_STATUS ON assistant_skill (assistant_id, status)');
            $this->addSql('CREATE INDEX IDX_ASSISTANT_SKILL_ASSISTANT_MODE ON assistant_skill (assistant_id, activation_mode)');
        }

        if (!$schema->hasTable('assistant_skill_data_unit')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE assistant_skill_data_unit (
                    assistant_skill_id BLOB NOT NULL,
                    data_unit_id BLOB NOT NULL,
                    PRIMARY KEY(assistant_skill_id, data_unit_id),
                    FOREIGN KEY (assistant_skill_id) REFERENCES assistant_skill (id) ON DELETE CASCADE,
                    FOREIGN KEY (data_unit_id) REFERENCES data_unit (id) ON DELETE CASCADE
                )
            SQL);

            $this->addSql('CREATE INDEX IDX_ASSISTANT_SKILL_DATA_UNIT_SKILL ON assistant_skill_data_unit (assistant_skill_id)');
            $this->addSql('CREATE INDEX IDX_ASSISTANT_SKILL_DATA_UNIT_DATA_UNIT ON assistant_skill_data_unit (data_unit_id)');
        }

        if ($schema->hasTable('message')) {
            $message = $schema->getTable('message');
            if (!$message->hasColumn('meta')) {
                $this->addSql('ALTER TABLE message ADD COLUMN meta CLOB DEFAULT NULL');
            }
        }
    }

    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('assistant_skill_data_unit')) {
            $this->addSql('DROP TABLE assistant_skill_data_unit');
        }

        if ($schema->hasTable('assistant_skill')) {
            $this->addSql('DROP TABLE assistant_skill');
        }

        if ($schema->hasTable('message') && $schema->getTable('message')->hasColumn('meta')) {
            $this->addSql('ALTER TABLE message DROP COLUMN meta');
        }

        if ($schema->hasTable('assistant') && $schema->getTable('assistant')->hasColumn('allowed_tools')) {
            $this->addSql('ALTER TABLE assistant DROP COLUMN allowed_tools');
        }
    }
}
