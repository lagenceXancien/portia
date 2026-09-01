<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version41900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Quarantine fallback READY coach sessions and purge stale duplicates before Coach launch';
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform || !$schema->hasTable('coach_sessions')) {
            return;
        }

        $this->addSql(<<<'SQL'
            UPDATE coach_sessions
            SET status = 'failed'
            WHERE status = 'ready'
              AND json_extract(content, '$.content_source') = 'fallback'
        SQL);

        $this->addSql("DELETE FROM coach_sessions WHERE status = 'ready' AND relevance_score IS NULL");

        $this->addSql(<<<'SQL'
            DELETE FROM coach_sessions
            WHERE status = 'ready'
              AND generated_at < datetime('now', '-30 days')
        SQL);
    }

    public function down(Schema $schema): void
    {
        // Purge migrations cannot be reversed.
    }
}
