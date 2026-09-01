<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        if ($schema->hasTable('coach_generation_attempts')) {
            if (!$schema->getTable('coach_generation_attempts')->hasColumn('source_count')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD source_count INT NOT NULL DEFAULT 0');
            }

            if (!$schema->getTable('coach_generation_attempts')->hasColumn('source_type_counts')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD source_type_counts JSON DEFAULT NULL');
            }

            if (!$schema->getTable('coach_generation_attempts')->hasColumn('context_status')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD context_status VARCHAR(32) DEFAULT NULL');
            }

            if (!$schema->getTable('coach_generation_attempts')->hasColumn('quality_rejection_code')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD quality_rejection_code VARCHAR(80) DEFAULT NULL');
            }

            if (!$schema->getTable('coach_generation_attempts')->hasColumn('quality_rejection_message')) {
                $this->addSql('ALTER TABLE coach_generation_attempts ADD quality_rejection_message LONGTEXT DEFAULT NULL');
            }
        }

        $this->addSql(
            "UPDATE learning_goals
                SET allowed_source_types = '[\"ai_conversation\",\"task\",\"note\",\"project\",\"document\"]'
              WHERE status = 'active'
                AND allowed_source_types IS NOT NULL
                AND JSON_VALID(allowed_source_types)
                AND JSON_LENGTH(allowed_source_types) = 2
                AND JSON_CONTAINS(allowed_source_types, JSON_QUOTE('ai_conversation'))
                AND JSON_CONTAINS(allowed_source_types, JSON_QUOTE('task'))"
        );
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('coach_generation_attempts')) {
            return;
        }

        $table = $schema->getTable('coach_generation_attempts');
        foreach ([
            'quality_rejection_message',
            'quality_rejection_code',
            'context_status',
            'source_type_counts',
            'source_count',
        ] as $column) {
            if ($table->hasColumn($column)) {
                $this->addSql(sprintf('ALTER TABLE coach_generation_attempts DROP COLUMN %s', $column));
            }
        }
    }
}
