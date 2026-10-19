<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the native AI watch domain, durable runs, sourced signals, alerts, digests and retention indexes.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch')) {
            return;
        }

        $this->addSql('CREATE TABLE watch (
            id BLOB NOT NULL, workspace_id BLOB NOT NULL, folder_id BLOB NOT NULL, owner_user_id BLOB DEFAULT NULL,
            name VARCHAR(160) NOT NULL, mode VARCHAR(16) NOT NULL, topic CLOB DEFAULT NULL,
            frequency_minutes INTEGER NOT NULL, status VARCHAR(16) NOT NULL, health VARCHAR(16) NOT NULL,
            min_confidence DOUBLE PRECISION NOT NULL, min_novelty DOUBLE PRECISION NOT NULL,
            notify_urgent BOOLEAN NOT NULL, digest_enabled BOOLEAN NOT NULL, digest_time VARCHAR(5) NOT NULL,
            timezone VARCHAR(64) NOT NULL, next_run_at DATETIME DEFAULT NULL, last_run_at DATETIME DEFAULT NULL,
            last_error_code VARCHAR(64) DEFAULT NULL, last_error_message CLOB DEFAULT NULL,
            consecutive_failures INTEGER NOT NULL, config JSON NOT NULL, lock_version INTEGER DEFAULT 1 NOT NULL,
            created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, archived_at DATETIME DEFAULT NULL,
            PRIMARY KEY(id),
            FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
            FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE,
            FOREIGN KEY (owner_user_id) REFERENCES user (id) ON DELETE SET NULL
        )');
        $this->addSql('CREATE INDEX IDX_WATCH_TENANT_STATUS ON watch (workspace_id, status)');
        $this->addSql('CREATE INDEX IDX_WATCH_FOLDER_STATUS ON watch (folder_id, status)');
        $this->addSql('CREATE INDEX IDX_WATCH_SCHEDULING ON watch (status, next_run_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_HEALTH ON watch (health, updated_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_OWNER ON watch (owner_user_id)');

        $this->addSql('CREATE TABLE watch_source (
            id BLOB NOT NULL, watch_id BLOB NOT NULL, kind VARCHAR(16) NOT NULL, value VARCHAR(2048) NOT NULL,
            canonical_key VARCHAR(64) NOT NULL, reliability DOUBLE PRECISION NOT NULL, is_primary BOOLEAN NOT NULL,
            state VARCHAR(16) NOT NULL, last_hash VARCHAR(64) DEFAULT NULL, last_fetched_at DATETIME DEFAULT NULL,
            etag VARCHAR(255) DEFAULT NULL, last_modified VARCHAR(255) DEFAULT NULL, metadata JSON NOT NULL,
            created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY(id), FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_SOURCE_CANONICAL ON watch_source (watch_id, canonical_key)');
        $this->addSql('CREATE INDEX IDX_WATCH_SOURCE_STATE ON watch_source (watch_id, state)');

        $this->addSql('CREATE TABLE watch_run (
            id BLOB NOT NULL, watch_id BLOB NOT NULL, idempotency_key VARCHAR(128) NOT NULL,
            workflow_id VARCHAR(255) DEFAULT NULL, status VARCHAR(16) NOT NULL, trigger_type VARCHAR(32) NOT NULL,
            stage VARCHAR(32) NOT NULL, documents_discovered INTEGER NOT NULL, documents_collected INTEGER NOT NULL,
            signals_created INTEGER NOT NULL, usage JSON NOT NULL, errors JSON NOT NULL,
            started_at DATETIME DEFAULT NULL, completed_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL,
            PRIMARY KEY(id), FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_RUN_IDEMPOTENCY ON watch_run (watch_id, idempotency_key)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_RUN_WORKFLOW ON watch_run (workflow_id)');
        $this->addSql('CREATE INDEX IDX_WATCH_RUN_HISTORY ON watch_run (watch_id, created_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_RUN_STATUS ON watch_run (status, created_at)');

        $this->addSql('CREATE TABLE watch_document (
            id BLOB NOT NULL, watch_id BLOB NOT NULL, run_id BLOB NOT NULL, source_id BLOB DEFAULT NULL,
            url VARCHAR(2048) NOT NULL, canonical_url_hash VARCHAR(64) NOT NULL, title VARCHAR(255) DEFAULT NULL,
            content_hash VARCHAR(64) NOT NULL, excerpt CLOB DEFAULT NULL, evidence_key VARCHAR(512) DEFAULT NULL,
            evidence_deleted_at DATETIME DEFAULT NULL, published_at DATETIME DEFAULT NULL, collected_at DATETIME NOT NULL,
            raw_expires_at DATETIME NOT NULL, metadata_expires_at DATETIME NOT NULL, metadata JSON NOT NULL,
            PRIMARY KEY(id),
            FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE,
            FOREIGN KEY (run_id) REFERENCES watch_run (id) ON DELETE CASCADE,
            FOREIGN KEY (source_id) REFERENCES watch_source (id) ON DELETE SET NULL
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_DOCUMENT_VERSION ON watch_document (watch_id, canonical_url_hash, content_hash)');
        $this->addSql('CREATE INDEX IDX_WATCH_DOCUMENT_HISTORY ON watch_document (watch_id, collected_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_DOCUMENT_RUN ON watch_document (run_id)');
        $this->addSql('CREATE INDEX IDX_WATCH_DOCUMENT_SOURCE ON watch_document (source_id)');
        $this->addSql('CREATE INDEX IDX_WATCH_DOCUMENT_RAW_RETENTION ON watch_document (raw_expires_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_DOCUMENT_META_RETENTION ON watch_document (metadata_expires_at)');

        $this->addSql('CREATE TABLE watch_signal (
            id BLOB NOT NULL, watch_id BLOB NOT NULL, run_id BLOB NOT NULL, claim CLOB NOT NULL,
            severity VARCHAR(16) NOT NULL, confidence DOUBLE PRECISION NOT NULL, novelty DOUBLE PRECISION NOT NULL,
            corroboration_count INTEGER NOT NULL, primary_official BOOLEAN NOT NULL, semantic_key VARCHAR(64) NOT NULL,
            evidence_refs JSON NOT NULL, disposition VARCHAR(16) NOT NULL, reviewed_at DATETIME DEFAULT NULL,
            review_note CLOB DEFAULT NULL, created_at DATETIME NOT NULL,
            PRIMARY KEY(id),
            FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE,
            FOREIGN KEY (run_id) REFERENCES watch_run (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_SIGNAL_RUN_SEMANTIC ON watch_signal (run_id, semantic_key)');
        $this->addSql('CREATE INDEX IDX_WATCH_SIGNAL_HISTORY ON watch_signal (watch_id, created_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_SIGNAL_REVIEW ON watch_signal (watch_id, disposition, created_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_SIGNAL_SCORING ON watch_signal (severity, confidence, novelty)');

        $this->addSql('CREATE TABLE watch_alert (
            id BLOB NOT NULL, watch_id BLOB NOT NULL, signal_id BLOB NOT NULL, semantic_key VARCHAR(64) NOT NULL,
            status VARCHAR(16) NOT NULL, channels JSON NOT NULL, delivery_state JSON NOT NULL,
            dedup_until DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, acknowledged_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY(id),
            FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE,
            FOREIGN KEY (signal_id) REFERENCES watch_signal (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_ALERT_SEMANTIC ON watch_alert (watch_id, semantic_key)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_ALERT_SIGNAL ON watch_alert (signal_id)');
        $this->addSql('CREATE INDEX IDX_WATCH_ALERT_HISTORY ON watch_alert (watch_id, created_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_ALERT_DELIVERY ON watch_alert (status, created_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_ALERT_DEDUP ON watch_alert (dedup_until)');

        $this->addSql('CREATE TABLE watch_digest (
            id BLOB NOT NULL, watch_id BLOB NOT NULL, window_start DATETIME NOT NULL, window_end DATETIME NOT NULL,
            scheduled_at DATETIME NOT NULL, timezone VARCHAR(64) NOT NULL, status VARCHAR(16) NOT NULL,
            summary CLOB DEFAULT NULL, signal_ids JSON NOT NULL, checksum VARCHAR(64) DEFAULT NULL,
            delivered_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL,
            PRIMARY KEY(id), FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_DIGEST_WINDOW ON watch_digest (watch_id, window_start, window_end)');
        $this->addSql('CREATE INDEX IDX_WATCH_DIGEST_DELIVERY ON watch_digest (status, scheduled_at)');

        $this->addSql('CREATE TABLE watch_feedback (
            id BLOB NOT NULL, watch_id BLOB NOT NULL, signal_id BLOB NOT NULL, alert_id BLOB DEFAULT NULL,
            user_id BLOB NOT NULL, type VARCHAR(24) NOT NULL, comment CLOB DEFAULT NULL, created_at DATETIME NOT NULL,
            PRIMARY KEY(id),
            FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE,
            FOREIGN KEY (signal_id) REFERENCES watch_signal (id) ON DELETE CASCADE,
            FOREIGN KEY (alert_id) REFERENCES watch_alert (id) ON DELETE SET NULL,
            FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_FEEDBACK_SIGNAL_USER ON watch_feedback (signal_id, user_id)');
        $this->addSql('CREATE INDEX IDX_WATCH_FEEDBACK_HISTORY ON watch_feedback (watch_id, created_at)');
        $this->addSql('CREATE INDEX IDX_WATCH_FEEDBACK_ALERT ON watch_feedback (alert_id)');
        $this->addSql('CREATE INDEX IDX_WATCH_FEEDBACK_USER ON watch_feedback (user_id)');
    }

    public function down(Schema $schema): void
    {
        foreach (['watch_feedback', 'watch_digest', 'watch_alert', 'watch_signal', 'watch_document', 'watch_run', 'watch_source', 'watch'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
    }
}
