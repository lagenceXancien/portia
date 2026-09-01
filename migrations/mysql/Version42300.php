<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds Coach evidence pack and retry diagnostics to generation attempts.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('coach_generation_attempts')) {
            return;
        }

        $table = $schema->getTable('coach_generation_attempts');

        if (!$table->hasColumn('evidence_count')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD evidence_count INT NOT NULL DEFAULT 0');
        }

        if (!$table->hasColumn('evidence_type_counts')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD evidence_type_counts JSON DEFAULT NULL');
        }

        if (!$table->hasColumn('planner_retry_count')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD planner_retry_count INT NOT NULL DEFAULT 0');
        }

        if (!$table->hasColumn('session_retry_count')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD session_retry_count INT NOT NULL DEFAULT 0');
        }

        if (!$table->hasColumn('last_stage')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD last_stage VARCHAR(32) DEFAULT NULL');
        }

        if (!$table->hasColumn('diagnostic_events')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD diagnostic_events JSON DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('coach_generation_attempts')) {
            return;
        }

        $table = $schema->getTable('coach_generation_attempts');
        foreach ([
            'diagnostic_events',
            'last_stage',
            'session_retry_count',
            'planner_retry_count',
            'evidence_type_counts',
            'evidence_count',
        ] as $column) {
            if ($table->hasColumn($column)) {
                $this->addSql(sprintf('ALTER TABLE coach_generation_attempts DROP COLUMN %s', $column));
            }
        }
    }
}
