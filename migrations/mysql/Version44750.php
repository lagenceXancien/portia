<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44750 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Scopes categories to PromptKit and assistants and categorizes assistants.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('category')) {
            $category = $schema->getTable('category');

            if (!$category->hasColumn('is_for_promptkit')) {
                $this->addSql(
                    'ALTER TABLE category ADD is_for_promptkit TINYINT(1) DEFAULT 1 NOT NULL'
                );
            }

            if (!$category->hasColumn('is_for_assistants')) {
                $this->addSql(
                    'ALTER TABLE category ADD is_for_assistants TINYINT(1) DEFAULT 0 NOT NULL'
                );
            }
        }

        if (!$schema->hasTable('assistant') || !$schema->hasTable('category')) {
            return;
        }

        $assistant = $schema->getTable('assistant');

        if (!$assistant->hasColumn('category_id')) {
            $this->addSql(
                "ALTER TABLE assistant ADD category_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)'"
            );
        }

        if (!$assistant->hasIndex('IDX_ASSISTANT_CATEGORY')) {
            $this->addSql(
                'CREATE INDEX IDX_ASSISTANT_CATEGORY ON assistant (category_id)'
            );
        }

        if (!$assistant->hasForeignKey('FK_ASSISTANT_CATEGORY')) {
            $this->addSql(
                'ALTER TABLE assistant ADD CONSTRAINT FK_ASSISTANT_CATEGORY FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('assistant')) {
            $assistant = $schema->getTable('assistant');

            if ($assistant->hasForeignKey('FK_ASSISTANT_CATEGORY')) {
                $this->addSql(
                    'ALTER TABLE assistant DROP FOREIGN KEY FK_ASSISTANT_CATEGORY'
                );
            }

            if ($assistant->hasIndex('IDX_ASSISTANT_CATEGORY')) {
                $this->addSql(
                    'DROP INDEX IDX_ASSISTANT_CATEGORY ON assistant'
                );
            }

            if ($assistant->hasColumn('category_id')) {
                $this->addSql('ALTER TABLE assistant DROP category_id');
            }
        }

        if (!$schema->hasTable('category')) {
            return;
        }

        $category = $schema->getTable('category');

        if ($category->hasColumn('is_for_promptkit')) {
            $this->addSql('ALTER TABLE category DROP is_for_promptkit');
        }

        if ($category->hasColumn('is_for_assistants')) {
            $this->addSql('ALTER TABLE category DROP is_for_assistants');
        }
    }
}
