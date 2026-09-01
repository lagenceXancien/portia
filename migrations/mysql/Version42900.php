<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
            $this->addSql('ALTER TABLE web_monitor ADD folder_id BINARY(16) DEFAULT NULL COMMENT \'(DC2Type:uuid_binary)\' AFTER user_id');
            $this->addSql('CREATE INDEX IDX_WEB_MONITOR_FOLDER ON web_monitor (folder_id)');
            $this->addSql('ALTER TABLE web_monitor ADD CONSTRAINT FK_WEB_MONITOR_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
        }

        if (!$schema->hasTable('web_ingestion_job')) {
            $this->addSql(
                'CREATE TABLE web_ingestion_job (
                    id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    workspace_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    user_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    folder_id BINARY(16) NOT NULL COMMENT \'(DC2Type:uuid_binary)\',
                    url VARCHAR(2048) NOT NULL,
                    provider_job_id VARCHAR(255) DEFAULT NULL,
                    selected_urls JSON DEFAULT NULL,
                    page_limit INT NOT NULL,
                    status VARCHAR(32) NOT NULL,
                    credits_used INT NOT NULL,
                    metadata JSON DEFAULT NULL,
                    created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
                    updated_at DATETIME DEFAULT NULL,
                    INDEX IDX_WEB_INGESTION_JOB_WORKSPACE (workspace_id),
                    INDEX IDX_WEB_INGESTION_JOB_FOLDER (folder_id),
                    INDEX IDX_WEB_INGESTION_JOB_PROVIDER (provider_job_id),
                    INDEX IDX_WEB_INGESTION_JOB_STATUS (status),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
            );
            $this->addSql('ALTER TABLE web_ingestion_job ADD CONSTRAINT FK_WEB_INGESTION_JOB_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE web_ingestion_job ADD CONSTRAINT FK_WEB_INGESTION_JOB_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
            $this->addSql('ALTER TABLE web_ingestion_job ADD CONSTRAINT FK_WEB_INGESTION_JOB_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
        }

        $this->backfillPlanFlags('plan');
        $this->backfillPlanFlags('plan_snapshot');
    }

    public function down(Schema $schema): void
    {
        $this->removePlanFlags('plan');
        $this->removePlanFlags('plan_snapshot');

        if ($schema->hasTable('web_ingestion_job')) {
            $this->addSql('ALTER TABLE web_ingestion_job DROP FOREIGN KEY FK_WEB_INGESTION_JOB_WORKSPACE');
            $this->addSql('ALTER TABLE web_ingestion_job DROP FOREIGN KEY FK_WEB_INGESTION_JOB_USER');
            $this->addSql('ALTER TABLE web_ingestion_job DROP FOREIGN KEY FK_WEB_INGESTION_JOB_FOLDER');
            $this->addSql('DROP TABLE web_ingestion_job');
        }

        if ($schema->hasTable('web_monitor') && $schema->getTable('web_monitor')->hasColumn('folder_id')) {
            $this->addSql('ALTER TABLE web_monitor DROP FOREIGN KEY FK_WEB_MONITOR_FOLDER');
            $this->addSql('DROP INDEX IDX_WEB_MONITOR_FOLDER ON web_monitor');
            $this->addSql('ALTER TABLE web_monitor DROP folder_id');
        }
    }

    private function backfillPlanFlags(string $table): void
    {
        $this->addSql(sprintf(
            "UPDATE %s SET config = JSON_SET(
                COALESCE(config, JSON_OBJECT()),
                '$.tools.web_extract',
                COALESCE(JSON_EXTRACT(config, '$.tools.web_extract'), JSON_EXTRACT('false', '$'))
            )",
            $table
        ));
    }

    private function removePlanFlags(string $table): void
    {
        $this->addSql(sprintf(
            "UPDATE %s SET config = JSON_REMOVE(config, '$.tools.web_extract') WHERE config IS NOT NULL",
            $table
        ));
    }
}
