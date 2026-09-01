<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Coach context audit fields and source defaults repair';
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform) {
            return;
        }

        if ($schema->hasTable('coach_generation_attempts')) {
            $table = $schema->getTable('coach_generation_attempts');

            if (!$table->hasColumn('source_count')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN source_count INTEGER NOT NULL DEFAULT 0');
            }

            if (!$table->hasColumn('source_type_counts')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN source_type_counts JSON DEFAULT NULL');
            }

            if (!$table->hasColumn('context_status')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN context_status VARCHAR(32) DEFAULT NULL');
            }

            if (!$table->hasColumn('quality_rejection_code')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN quality_rejection_code VARCHAR(80) DEFAULT NULL');
            }

            if (!$table->hasColumn('quality_rejection_message')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN quality_rejection_message CLOB DEFAULT NULL');
            }
        }

        $this->addSql(
            "UPDATE learning_goals
                SET allowed_source_types = '[\"ai_conversation\",\"task\",\"note\",\"project\",\"document\"]'
              WHERE status = 'active'
                AND allowed_source_types IS NOT NULL
                AND json_valid(allowed_source_types)
                AND json_array_length(allowed_source_types) = 2
                AND EXISTS (SELECT 1 FROM json_each(allowed_source_types) WHERE value = 'ai_conversation')
                AND EXISTS (SELECT 1 FROM json_each(allowed_source_types) WHERE value = 'task')"
        );
    }

    public function down(Schema $schema): void
    {
        // SQLite cannot reliably drop columns across supported versions here.
    }
}
