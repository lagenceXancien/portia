<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        // Keep fallback content for analytics, but never leave it publishable.
        $this->addSql(<<<'SQL'
            UPDATE coach_sessions
            SET status = 'failed'
            WHERE status = 'ready'
              AND JSON_UNQUOTE(JSON_EXTRACT(content, '$.content_source')) = 'fallback'
        SQL);

        // Remove sessions that failed to generate real content (no relevance score)
        $this->addSql(
            "DELETE FROM coach_sessions WHERE status = 'ready' AND relevance_score IS NULL"
        );

        // Remove duplicate READY sessions per goal — keep only the most recent
        $this->addSql(<<<'SQL'
            DELETE s1 FROM coach_sessions s1
            INNER JOIN coach_sessions s2
              ON s1.goal_id = s2.goal_id
              AND s1.status = 'ready'
              AND s2.status = 'ready'
              AND s1.generated_at < s2.generated_at
        SQL);

        // Remove READY sessions older than 30 days (stale, will never be consumed)
        $this->addSql(
            "DELETE FROM coach_sessions WHERE status = 'ready' AND generated_at < DATE_SUB(NOW(), INTERVAL 30 DAY)"
        );
    }

    public function down(Schema $schema): void
    {
        // Purge migrations cannot be reversed
    }
}
