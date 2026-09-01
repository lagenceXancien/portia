<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                    id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    workspace_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    user_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    url VARCHAR(2048) NOT NULL,
                    title VARCHAR(255) DEFAULT NULL,
                    frequency_minutes INT NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    last_hash VARCHAR(64) DEFAULT NULL,
                    last_summary LONGTEXT DEFAULT NULL,
                    last_checked_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    next_check_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    metadata JSON DEFAULT NULL,
                    INDEX IDX_WEB_MONITOR_WORKSPACE (workspace_id),
                    INDEX IDX_WEB_MONITOR_USER (user_id),
                    INDEX IDX_WEB_MONITOR_DUE (status, next_check_at),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
            );

            $this->addSql('ALTER TABLE web_monitor ADD CONSTRAINT FK_WEB_MONITOR_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE web_monitor ADD CONSTRAINT FK_WEB_MONITOR_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        }

        $this->backfillPlanFlags('plan');
        $this->backfillPlanFlags('plan_snapshot');
    }

    public function down(Schema $schema): void
    {
        $this->removePlanFlags('plan');
        $this->removePlanFlags('plan_snapshot');

        if (!$schema->hasTable('web_monitor')) {
            return;
        }

        $this->addSql('ALTER TABLE web_monitor DROP FOREIGN KEY FK_WEB_MONITOR_WORKSPACE');
        $this->addSql('ALTER TABLE web_monitor DROP FOREIGN KEY FK_WEB_MONITOR_USER');
        $this->addSql('DROP TABLE web_monitor');
    }

    private function backfillPlanFlags(string $table): void
    {
        $this->addSql(sprintf(
            "UPDATE %s SET config = JSON_SET(
                COALESCE(config, JSON_OBJECT()),
                '$.tools.web_search',
                COALESCE(JSON_EXTRACT(config, '$.tools.web_search'), JSON_EXTRACT(config, '$.tools.google_search'), JSON_EXTRACT('false', '$')),
                '$.tools.web_read',
                COALESCE(JSON_EXTRACT(config, '$.tools.web_read'), JSON_EXTRACT(config, '$.tools.web_scrap'), JSON_EXTRACT('false', '$')),
                '$.tools.site_map',
                COALESCE(JSON_EXTRACT(config, '$.tools.site_map'), JSON_EXTRACT('false', '$')),
                '$.tools.site_crawl',
                COALESCE(JSON_EXTRACT(config, '$.tools.site_crawl'), JSON_EXTRACT('false', '$')),
                '$.tools.web_monitor',
                COALESCE(JSON_EXTRACT(config, '$.tools.web_monitor'), JSON_EXTRACT('false', '$'))
            )",
            $table
        ));
    }

    private function removePlanFlags(string $table): void
    {
        $this->addSql(sprintf(
            "UPDATE %s SET config = JSON_REMOVE(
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
