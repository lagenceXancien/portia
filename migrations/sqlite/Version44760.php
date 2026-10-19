<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44760 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keeps watch signal provenance and freshness, run summaries and per user read state.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch_signal')) {
            $signal = $schema->getTable('watch_signal');

            // Source domains are durable metadata: they must outlive the raw
            // evidence purged at 90 days, so they live on the signal rather
            // than behind a join on watch_document.
            if (!$signal->hasColumn('source_domains')) {
                $this->addSql(
                    'ALTER TABLE watch_signal ADD COLUMN source_domains CLOB DEFAULT NULL'
                );
            }

            if (!$signal->hasColumn('published_at')) {
                $this->addSql(
                    'ALTER TABLE watch_signal ADD COLUMN published_at DATETIME DEFAULT NULL'
                );
            }
        }

        if ($schema->hasTable('watch_run') && !$schema->getTable('watch_run')->hasColumn('summary')) {
            $this->addSql('ALTER TABLE watch_run ADD COLUMN summary CLOB DEFAULT NULL');
        }

        if (!$schema->hasTable('watch_read_state')) {
            $this->addSql(
                'CREATE TABLE watch_read_state ('
                . 'id BLOB NOT NULL, '
                . 'user_id BLOB NOT NULL, '
                . 'watch_id BLOB NOT NULL, '
                . 'last_read_at DATETIME NOT NULL, '
                . 'PRIMARY KEY(id)'
                . ')'
            );
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_WATCH_READ_STATE ON watch_read_state (user_id, watch_id)'
            );
            $this->addSql(
                'CREATE INDEX IDX_WATCH_READ_STATE_WATCH ON watch_read_state (watch_id)'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('watch_read_state')) {
            $this->addSql('DROP TABLE watch_read_state');
        }

        if ($schema->hasTable('watch_run') && $schema->getTable('watch_run')->hasColumn('summary')) {
            $this->addSql('ALTER TABLE watch_run DROP COLUMN summary');
        }

        if (!$schema->hasTable('watch_signal')) {
            return;
        }

        $signal = $schema->getTable('watch_signal');

        if ($signal->hasColumn('published_at')) {
            $this->addSql('ALTER TABLE watch_signal DROP COLUMN published_at');
        }

        if ($signal->hasColumn('source_domains')) {
            $this->addSql('ALTER TABLE watch_signal DROP COLUMN source_domains');
        }
    }
}
