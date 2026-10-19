<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
                    'ALTER TABLE category ADD COLUMN is_for_promptkit BOOLEAN DEFAULT 1 NOT NULL'
                );
            }

            if (!$category->hasColumn('is_for_assistants')) {
                $this->addSql(
                    'ALTER TABLE category ADD COLUMN is_for_assistants BOOLEAN DEFAULT 0 NOT NULL'
                );
            }
        }

        if (!$schema->hasTable('assistant')) {
            return;
        }

        $assistant = $schema->getTable('assistant');

        if (!$assistant->hasColumn('category_id')) {
            $this->addSql(
                'ALTER TABLE assistant ADD COLUMN category_id BLOB DEFAULT NULL'
            );
        }

        if (!$assistant->hasIndex('IDX_ASSISTANT_CATEGORY')) {
            $this->addSql(
                'CREATE INDEX IDX_ASSISTANT_CATEGORY ON assistant (category_id)'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('assistant')) {
            $assistant = $schema->getTable('assistant');

            if ($assistant->hasIndex('IDX_ASSISTANT_CATEGORY')) {
                $this->addSql('DROP INDEX IDX_ASSISTANT_CATEGORY');
            }

            if ($assistant->hasColumn('category_id')) {
                $this->addSql(
                    'ALTER TABLE assistant DROP COLUMN category_id'
                );
            }
        }

        if (!$schema->hasTable('category')) {
            return;
        }

        $category = $schema->getTable('category');

        if ($category->hasColumn('is_for_promptkit')) {
            $this->addSql(
                'ALTER TABLE category DROP COLUMN is_for_promptkit'
            );
        }

        if ($category->hasColumn('is_for_assistants')) {
            $this->addSql(
                'ALTER TABLE category DROP COLUMN is_for_assistants'
            );
        }
    }
}
