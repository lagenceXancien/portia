<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        if ($schema->hasTable('assistant')) {
            $assistant = $schema->getTable('assistant');
            if (!$assistant->hasColumn('allowed_tools')) {
                $this->addSql('ALTER TABLE assistant ADD allowed_tools JSON DEFAULT NULL');
            }
        }

        if (!$schema->hasTable('assistant_skill')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE assistant_skill (
                    id BINARY(16) NOT NULL,
                    assistant_id BINARY(16) NOT NULL,
                    slug VARCHAR(120) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    description VARCHAR(500) DEFAULT NULL,
                    trigger_description LONGTEXT DEFAULT NULL,
                    instructions LONGTEXT DEFAULT NULL,
                    allowed_tools JSON DEFAULT NULL,
                    activation_mode VARCHAR(24) NOT NULL,
                    status SMALLINT NOT NULL,
                    position NUMERIC(21, 20) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    UNIQUE INDEX UNIQ_ASSISTANT_SKILL_ASSISTANT_SLUG (assistant_id, slug),
                    INDEX IDX_ASSISTANT_SKILL_ASSISTANT (assistant_id),
                    INDEX IDX_ASSISTANT_SKILL_ASSISTANT_STATUS (assistant_id, status),
                    INDEX IDX_ASSISTANT_SKILL_ASSISTANT_MODE (assistant_id, activation_mode),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE assistant_skill ADD CONSTRAINT FK_ASSISTANT_SKILL_ASSISTANT FOREIGN KEY (assistant_id) REFERENCES assistant (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('assistant_skill_data_unit')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE assistant_skill_data_unit (
                    assistant_skill_id BINARY(16) NOT NULL,
                    data_unit_id BINARY(16) NOT NULL,
                    INDEX IDX_ASSISTANT_SKILL_DATA_UNIT_SKILL (assistant_skill_id),
                    INDEX IDX_ASSISTANT_SKILL_DATA_UNIT_DATA_UNIT (data_unit_id),
                    PRIMARY KEY(assistant_skill_id, data_unit_id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

            $this->addSql('ALTER TABLE assistant_skill_data_unit ADD CONSTRAINT FK_ASSISTANT_SKILL_DATA_UNIT_SKILL FOREIGN KEY (assistant_skill_id) REFERENCES assistant_skill (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE assistant_skill_data_unit ADD CONSTRAINT FK_ASSISTANT_SKILL_DATA_UNIT_DATA_UNIT FOREIGN KEY (data_unit_id) REFERENCES data_unit (id) ON DELETE CASCADE');
        }

        if ($schema->hasTable('message')) {
            $message = $schema->getTable('message');
            if (!$message->hasColumn('meta')) {
                $this->addSql('ALTER TABLE message ADD meta JSON DEFAULT NULL');
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('assistant_skill_data_unit')) {
            $table = $schema->getTable('assistant_skill_data_unit');

            if ($table->hasForeignKey('FK_ASSISTANT_SKILL_DATA_UNIT_SKILL')) {
                $this->addSql('ALTER TABLE assistant_skill_data_unit DROP FOREIGN KEY FK_ASSISTANT_SKILL_DATA_UNIT_SKILL');
            }

            if ($table->hasForeignKey('FK_ASSISTANT_SKILL_DATA_UNIT_DATA_UNIT')) {
                $this->addSql('ALTER TABLE assistant_skill_data_unit DROP FOREIGN KEY FK_ASSISTANT_SKILL_DATA_UNIT_DATA_UNIT');
            }

            $this->addSql('DROP TABLE assistant_skill_data_unit');
        }

        if ($schema->hasTable('assistant_skill')) {
            $table = $schema->getTable('assistant_skill');

            if ($table->hasForeignKey('FK_ASSISTANT_SKILL_ASSISTANT')) {
                $this->addSql('ALTER TABLE assistant_skill DROP FOREIGN KEY FK_ASSISTANT_SKILL_ASSISTANT');
            }

            $this->addSql('DROP TABLE assistant_skill');
        }

        if ($schema->hasTable('message')) {
            $message = $schema->getTable('message');
            if ($message->hasColumn('meta')) {
                $this->addSql('ALTER TABLE message DROP meta');
            }
        }

        if ($schema->hasTable('assistant')) {
            $assistant = $schema->getTable('assistant');
            if ($assistant->hasColumn('allowed_tools')) {
                $this->addSql('ALTER TABLE assistant DROP allowed_tools');
            }
        }
    }
}
