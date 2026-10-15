<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44810 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reserves monthly Watch provider credits atomically and leases Web ingestion synchronization.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch_run')) {
            $run = $schema->getTable('watch_run');
            if (!$run->hasColumn('quota_period_start')) {
                $this->addSql(
                    "ALTER TABLE watch_run ADD quota_period_start DATETIME DEFAULT NULL"
                    . " COMMENT '(DC2Type:datetime_immutable)'"
                );
            }
            if (!$run->hasColumn('provider_credits_reserved')) {
                $this->addSql(
                    'ALTER TABLE watch_run ADD provider_credits_reserved NUMERIC(23, 11) '
                    . "DEFAULT '0' NOT NULL"
                );
            }
            if (!$run->hasColumn('provider_credits_committed')) {
                $this->addSql(
                    'ALTER TABLE watch_run ADD provider_credits_committed NUMERIC(23, 11) '
                    . "DEFAULT '0' NOT NULL"
                );
            }
            if (!$run->hasColumn('quota_status')) {
                $this->addSql(
                    "ALTER TABLE watch_run ADD quota_status VARCHAR(16) DEFAULT 'unreserved' NOT NULL"
                );
            }
            if (!$run->hasColumn('quota_expires_at')) {
                $this->addSql(
                    "ALTER TABLE watch_run ADD quota_expires_at DATETIME DEFAULT NULL"
                    . " COMMENT '(DC2Type:datetime_immutable)'"
                );
            }
            if (!$run->hasColumn('quota_settled_at')) {
                $this->addSql(
                    "ALTER TABLE watch_run ADD quota_settled_at DATETIME DEFAULT NULL"
                    . " COMMENT '(DC2Type:datetime_immutable)'"
                );
            }

            $this->addSql(
                "UPDATE watch_run SET "
                . "quota_period_start = STR_TO_DATE(DATE_FORMAT(created_at, '%Y-%m-01'), '%Y-%m-%d'), "
                . "provider_credits_reserved = 0, "
                . "provider_credits_committed = COALESCE("
                . "CAST(JSON_UNQUOTE(JSON_EXTRACT(`usage`, '$.provider_credits')) AS DECIMAL(23, 11)), 0), "
                . "quota_status = CASE WHEN COALESCE("
                . "CAST(JSON_UNQUOTE(JSON_EXTRACT(`usage`, '$.provider_credits')) AS DECIMAL(23, 11)), 0) > 0 "
                . "THEN 'settled' ELSE 'released' END, "
                . 'quota_settled_at = COALESCE(completed_at, created_at) '
                . 'WHERE quota_period_start IS NULL'
            );
            $this->addSql(
                "ALTER TABLE watch_run MODIFY quota_period_start DATETIME NOT NULL"
                . " COMMENT '(DC2Type:datetime_immutable)'"
            );
            if (!$run->hasIndex('IDX_WATCH_RUN_MONTHLY_QUOTA')) {
                $this->addSql(
                    'CREATE INDEX IDX_WATCH_RUN_MONTHLY_QUOTA '
                    . 'ON watch_run (quota_period_start, quota_status, watch_id)'
                );
            }
        }

        if ($schema->hasTable('web_ingestion_job')) {
            $job = $schema->getTable('web_ingestion_job');
            if (!$job->hasColumn('credit_reservation_id')) {
                $this->addSql(
                    'ALTER TABLE web_ingestion_job ADD credit_reservation_id VARCHAR(36) DEFAULT NULL'
                );
            }
            if (!$job->hasColumn('sync_lease_token')) {
                $this->addSql(
                    'ALTER TABLE web_ingestion_job ADD sync_lease_token VARCHAR(64) DEFAULT NULL'
                );
            }
            if (!$job->hasColumn('sync_lease_expires_at')) {
                $this->addSql(
                    "ALTER TABLE web_ingestion_job ADD sync_lease_expires_at DATETIME DEFAULT NULL"
                    . " COMMENT '(DC2Type:datetime_immutable)'"
                );
            }
            if (!$job->hasIndex('IDX_WEB_INGESTION_JOB_SYNC_LEASE')) {
                $this->addSql(
                    'CREATE INDEX IDX_WEB_INGESTION_JOB_SYNC_LEASE '
                    . 'ON web_ingestion_job (status, sync_lease_expires_at)'
                );
            }
            if (!$job->hasIndex('UNIQ_WEB_INGESTION_JOB_RESERVATION')) {
                $this->addSql(
                    'CREATE UNIQUE INDEX UNIQ_WEB_INGESTION_JOB_RESERVATION '
                    . 'ON web_ingestion_job (credit_reservation_id)'
                );
            }
        }

        if ($schema->hasTable('credit_reservation')) {
            $reservation = $schema->getTable('credit_reservation');
            if (!$reservation->hasColumn('expiry_policy')) {
                $this->addSql(
                    "ALTER TABLE credit_reservation ADD expiry_policy VARCHAR(32) "
                    . "DEFAULT 'release' NOT NULL"
                );
            }
            if (!$reservation->hasColumn('request_fingerprint')) {
                $this->addSql(
                    "ALTER TABLE credit_reservation ADD request_fingerprint VARCHAR(64) DEFAULT '"
                    . str_repeat('0', 64)
                    . "' NOT NULL"
                );
            }
            if (!$reservation->hasColumn('provider_result')) {
                $this->addSql(
                    'ALTER TABLE credit_reservation ADD provider_result LONGTEXT DEFAULT NULL'
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('credit_reservation')) {
            $reservation = $schema->getTable('credit_reservation');
            if ($reservation->hasColumn('provider_result')) {
                $this->addSql(
                    'ALTER TABLE credit_reservation DROP provider_result'
                );
            }
            if ($reservation->hasColumn('expiry_policy')) {
                $this->addSql('ALTER TABLE credit_reservation DROP expiry_policy');
            }
            if ($reservation->hasColumn('request_fingerprint')) {
                $this->addSql('ALTER TABLE credit_reservation DROP request_fingerprint');
            }
        }
        if ($schema->hasTable('web_ingestion_job')) {
            $job = $schema->getTable('web_ingestion_job');
            if ($job->hasIndex('UNIQ_WEB_INGESTION_JOB_RESERVATION')) {
                $this->addSql(
                    'DROP INDEX UNIQ_WEB_INGESTION_JOB_RESERVATION ON web_ingestion_job'
                );
            }
            if ($job->hasIndex('IDX_WEB_INGESTION_JOB_SYNC_LEASE')) {
                $this->addSql('DROP INDEX IDX_WEB_INGESTION_JOB_SYNC_LEASE ON web_ingestion_job');
            }
            foreach (['sync_lease_expires_at', 'sync_lease_token', 'credit_reservation_id'] as $column) {
                if ($job->hasColumn($column)) {
                    $this->addSql('ALTER TABLE web_ingestion_job DROP ' . $column);
                }
            }
        }
        if ($schema->hasTable('watch_run')) {
            $run = $schema->getTable('watch_run');
            if ($run->hasIndex('IDX_WATCH_RUN_MONTHLY_QUOTA')) {
                $this->addSql('DROP INDEX IDX_WATCH_RUN_MONTHLY_QUOTA ON watch_run');
            }
            foreach (
                [
                    'quota_settled_at',
                    'quota_expires_at',
                    'quota_status',
                    'provider_credits_committed',
                    'provider_credits_reserved',
                    'quota_period_start',
                ] as $column
            ) {
                if ($run->hasColumn($column)) {
                    $this->addSql('ALTER TABLE watch_run DROP ' . $column);
                }
            }
        }
    }
}
