<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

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
            $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN evidence_count INTEGER NOT NULL DEFAULT 0');
        }

        if (!$table->hasColumn('evidence_type_counts')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN evidence_type_counts JSON DEFAULT NULL');
        }

        if (!$table->hasColumn('planner_retry_count')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN planner_retry_count INTEGER NOT NULL DEFAULT 0');
        }

        if (!$table->hasColumn('session_retry_count')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN session_retry_count INTEGER NOT NULL DEFAULT 0');
        }

        if (!$table->hasColumn('last_stage')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN last_stage VARCHAR(32) DEFAULT NULL');
        }

        if (!$table->hasColumn('diagnostic_events')) {
            $this->addSql('ALTER TABLE coach_generation_attempts ADD COLUMN diagnostic_events JSON DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        // SQLite cannot drop columns reliably without rebuilding the table.
    }
}
