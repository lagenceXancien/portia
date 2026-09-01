<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds neutral web research tools and web monitor storage.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('web_monitor')) {
            $this->addSql(
                'CREATE TABLE web_monitor (
                    id BLOB NOT NULL,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    url VARCHAR(2048) NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    frequency_minutes INTEGER NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    last_hash VARCHAR(64) DEFAULT NULL,
                    last_summary CLOB DEFAULT NULL,
                    last_checked_at DATETIME DEFAULT NULL,
                    next_check_at DATETIME NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    metadata CLOB DEFAULT NULL,
                    PRIMARY KEY(id),
                    CONSTRAINT FK_WEB_MONITOR_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT FK_WEB_MONITOR_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
                )'
            );

            $this->addSql('CREATE INDEX IDX_WEB_MONITOR_WORKSPACE ON web_monitor (workspace_id)');
            $this->addSql('CREATE INDEX IDX_WEB_MONITOR_USER ON web_monitor (user_id)');
            $this->addSql('CREATE INDEX IDX_WEB_MONITOR_DUE ON web_monitor (status, next_check_at)');
        }

        $this->backfillPlanFlags('plan');
        $this->backfillPlanFlags('plan_snapshot');
    }

    public function down(Schema $schema): void
    {
        $this->removePlanFlags('plan');
        $this->removePlanFlags('plan_snapshot');

        if ($schema->hasTable('web_monitor')) {
            $this->addSql('DROP TABLE web_monitor');
        }
    }

    private function backfillPlanFlags(string $table): void
    {
        $this->addSql(sprintf(
            "UPDATE %s SET config = json_set(
                COALESCE(config, '{}'),
                '$.tools.web_search',
                COALESCE(json_extract(config, '$.tools.web_search'), json_extract(config, '$.tools.google_search'), 0),
                '$.tools.web_read',
                COALESCE(json_extract(config, '$.tools.web_read'), json_extract(config, '$.tools.web_scrap'), 0),
                '$.tools.site_map',
                COALESCE(json_extract(config, '$.tools.site_map'), 0),
                '$.tools.site_crawl',
                COALESCE(json_extract(config, '$.tools.site_crawl'), 0),
                '$.tools.web_monitor',
                COALESCE(json_extract(config, '$.tools.web_monitor'), 0)
            )",
            $table
        ));
    }

    private function removePlanFlags(string $table): void
    {
        $this->addSql(sprintf(
            "UPDATE %s SET config = json_remove(
                config,
                '$.tools.web_search',
                '$.tools.web_read',
                '$.tools.site_map',
                '$.tools.site_crawl',
                '$.tools.web_monitor'
            ) WHERE config IS NOT NULL",
            $table
        ));
    }
}
