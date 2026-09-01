<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds web extraction and controlled work folder web ingestion jobs.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('web_monitor') && !$schema->getTable('web_monitor')->hasColumn('folder_id')) {
            $this->addSql('ALTER TABLE web_monitor ADD folder_id BLOB DEFAULT NULL');
            $this->addSql('CREATE INDEX IDX_WEB_MONITOR_FOLDER ON web_monitor (folder_id)');
        }

        if (!$schema->hasTable('web_ingestion_job')) {
            $this->addSql(
                'CREATE TABLE web_ingestion_job (
                    id BLOB NOT NULL,
                    workspace_id BLOB NOT NULL,
                    user_id BLOB NOT NULL,
                    folder_id BLOB NOT NULL,
                    url VARCHAR(2048) NOT NULL,
                    provider_job_id VARCHAR(255) DEFAULT NULL,
                    selected_urls CLOB DEFAULT NULL,
                    page_limit INTEGER NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    credits_used INTEGER NOT NULL,
                    metadata CLOB DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    PRIMARY KEY(id),
                    CONSTRAINT FK_WEB_INGESTION_JOB_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT FK_WEB_INGESTION_JOB_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
                    CONSTRAINT FK_WEB_INGESTION_JOB_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE
                )'
            );
            $this->addSql('CREATE INDEX IDX_WEB_INGESTION_JOB_WORKSPACE ON web_ingestion_job (workspace_id)');
            $this->addSql('CREATE INDEX IDX_WEB_INGESTION_JOB_FOLDER ON web_ingestion_job (folder_id)');
            $this->addSql('CREATE INDEX IDX_WEB_INGESTION_JOB_PROVIDER ON web_ingestion_job (provider_job_id)');
            $this->addSql('CREATE INDEX IDX_WEB_INGESTION_JOB_STATUS ON web_ingestion_job (status)');
        }

        $this->backfillPlanFlags('plan');
        $this->backfillPlanFlags('plan_snapshot');
    }

    public function down(Schema $schema): void
    {
        $this->removePlanFlags('plan');
        $this->removePlanFlags('plan_snapshot');

        if ($schema->hasTable('web_ingestion_job')) {
            $this->addSql('DROP TABLE web_ingestion_job');
        }

        if ($schema->hasTable('web_monitor') && $schema->getTable('web_monitor')->hasColumn('folder_id')) {
            $this->addSql('DROP INDEX IF EXISTS IDX_WEB_MONITOR_FOLDER');
            $this->addSql('ALTER TABLE web_monitor DROP COLUMN folder_id');
        }
    }

    private function backfillPlanFlags(string $table): void
    {
        $this->addSql(sprintf(
            "UPDATE %s SET config = json_set(
                COALESCE(config, '{}'),
                '$.tools.web_extract',
                COALESCE(json_extract(config, '$.tools.web_extract'), 0)
            )",
            $table
        ));
    }

    private function removePlanFlags(string $table): void
    {
        $this->addSql(sprintf(
            "UPDATE %s SET config = json_remove(config, '$.tools.web_extract') WHERE config IS NOT NULL",
            $table
        ));
    }
}
