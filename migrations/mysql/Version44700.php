<?php

declare(strict_types=1);

namespace Migrations\MySql;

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

        $this->addSql("CREATE TABLE watch (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            workspace_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            folder_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            owner_user_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)',
            name VARCHAR(160) NOT NULL,
            mode VARCHAR(16) NOT NULL,
            topic LONGTEXT DEFAULT NULL,
            frequency_minutes INT NOT NULL,
            status VARCHAR(16) NOT NULL,
            health VARCHAR(16) NOT NULL,
            min_confidence DOUBLE PRECISION NOT NULL,
            min_novelty DOUBLE PRECISION NOT NULL,
            notify_urgent TINYINT(1) NOT NULL,
            digest_enabled TINYINT(1) NOT NULL,
            digest_time VARCHAR(5) NOT NULL,
            timezone VARCHAR(64) NOT NULL,
            next_run_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            last_run_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            last_error_code VARCHAR(64) DEFAULT NULL,
            last_error_message LONGTEXT DEFAULT NULL,
            consecutive_failures INT NOT NULL,
            config JSON NOT NULL,
            lock_version INT DEFAULT 1 NOT NULL,
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            archived_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            INDEX IDX_WATCH_TENANT_STATUS (workspace_id, status),
            INDEX IDX_WATCH_FOLDER_STATUS (folder_id, status),
            INDEX IDX_WATCH_SCHEDULING (status, next_run_at),
            INDEX IDX_WATCH_HEALTH (health, updated_at),
            INDEX IDX_WATCH_OWNER (owner_user_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE watch ADD CONSTRAINT FK_WATCH_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE watch ADD CONSTRAINT FK_WATCH_FOLDER FOREIGN KEY (folder_id) REFERENCES work_folder (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE watch ADD CONSTRAINT FK_WATCH_OWNER FOREIGN KEY (owner_user_id) REFERENCES user (id) ON DELETE SET NULL');

        $this->addSql("CREATE TABLE watch_source (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            watch_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            kind VARCHAR(16) NOT NULL,
            value VARCHAR(2048) NOT NULL,
            canonical_key VARCHAR(64) NOT NULL,
            reliability DOUBLE PRECISION NOT NULL,
            is_primary TINYINT(1) NOT NULL,
            state VARCHAR(16) NOT NULL,
            last_hash VARCHAR(64) DEFAULT NULL,
            last_fetched_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            etag VARCHAR(255) DEFAULT NULL,
            last_modified VARCHAR(255) DEFAULT NULL,
            metadata JSON NOT NULL,
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            UNIQUE INDEX UNIQ_WATCH_SOURCE_CANONICAL (watch_id, canonical_key),
            INDEX IDX_WATCH_SOURCE_STATE (watch_id, state),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE watch_source ADD CONSTRAINT FK_WATCH_SOURCE_WATCH FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE');

        $this->addSql("CREATE TABLE watch_run (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            watch_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            idempotency_key VARCHAR(128) NOT NULL,
            workflow_id VARCHAR(255) DEFAULT NULL,
            status VARCHAR(16) NOT NULL,
            trigger_type VARCHAR(32) NOT NULL,
            stage VARCHAR(32) NOT NULL,
            documents_discovered INT NOT NULL,
            documents_collected INT NOT NULL,
            signals_created INT NOT NULL,
            `usage` JSON NOT NULL,
            errors JSON NOT NULL,
            started_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            completed_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            UNIQUE INDEX UNIQ_WATCH_RUN_IDEMPOTENCY (watch_id, idempotency_key),
            UNIQUE INDEX UNIQ_WATCH_RUN_WORKFLOW (workflow_id),
            INDEX IDX_WATCH_RUN_HISTORY (watch_id, created_at),
            INDEX IDX_WATCH_RUN_STATUS (status, created_at),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE watch_run ADD CONSTRAINT FK_WATCH_RUN_WATCH FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE');

        $this->addSql("CREATE TABLE watch_document (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            watch_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            run_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            source_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)',
            url VARCHAR(2048) NOT NULL,
            canonical_url_hash VARCHAR(64) NOT NULL,
            title VARCHAR(255) DEFAULT NULL,
            content_hash VARCHAR(64) NOT NULL,
            excerpt LONGTEXT DEFAULT NULL,
            evidence_key VARCHAR(512) DEFAULT NULL,
            evidence_deleted_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            published_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            collected_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            raw_expires_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            metadata_expires_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            metadata JSON NOT NULL,
            UNIQUE INDEX UNIQ_WATCH_DOCUMENT_VERSION (watch_id, canonical_url_hash, content_hash),
            INDEX IDX_WATCH_DOCUMENT_HISTORY (watch_id, collected_at),
            INDEX IDX_WATCH_DOCUMENT_RUN (run_id),
            INDEX IDX_WATCH_DOCUMENT_SOURCE (source_id),
            INDEX IDX_WATCH_DOCUMENT_RAW_RETENTION (raw_expires_at),
            INDEX IDX_WATCH_DOCUMENT_META_RETENTION (metadata_expires_at),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE watch_document ADD CONSTRAINT FK_WATCH_DOCUMENT_WATCH FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE watch_document ADD CONSTRAINT FK_WATCH_DOCUMENT_RUN FOREIGN KEY (run_id) REFERENCES watch_run (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE watch_document ADD CONSTRAINT FK_WATCH_DOCUMENT_SOURCE FOREIGN KEY (source_id) REFERENCES watch_source (id) ON DELETE SET NULL');

        $this->addSql("CREATE TABLE watch_signal (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            watch_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            run_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            claim LONGTEXT NOT NULL,
            severity VARCHAR(16) NOT NULL,
            confidence DOUBLE PRECISION NOT NULL,
            novelty DOUBLE PRECISION NOT NULL,
            corroboration_count INT NOT NULL,
            primary_official TINYINT(1) NOT NULL,
            semantic_key VARCHAR(64) NOT NULL,
            evidence_refs JSON NOT NULL,
            disposition VARCHAR(16) NOT NULL,
            reviewed_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            review_note LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            UNIQUE INDEX UNIQ_WATCH_SIGNAL_RUN_SEMANTIC (run_id, semantic_key),
            INDEX IDX_WATCH_SIGNAL_HISTORY (watch_id, created_at),
            INDEX IDX_WATCH_SIGNAL_REVIEW (watch_id, disposition, created_at),
            INDEX IDX_WATCH_SIGNAL_SCORING (severity, confidence, novelty),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE watch_signal ADD CONSTRAINT FK_WATCH_SIGNAL_WATCH FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE watch_signal ADD CONSTRAINT FK_WATCH_SIGNAL_RUN FOREIGN KEY (run_id) REFERENCES watch_run (id) ON DELETE CASCADE');

        $this->addSql("CREATE TABLE watch_alert (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            watch_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            signal_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            semantic_key VARCHAR(64) NOT NULL,
            status VARCHAR(16) NOT NULL,
            channels JSON NOT NULL,
            delivery_state JSON NOT NULL,
            dedup_until DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            delivered_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            acknowledged_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            UNIQUE INDEX UNIQ_WATCH_ALERT_SEMANTIC (watch_id, semantic_key),
            UNIQUE INDEX UNIQ_WATCH_ALERT_SIGNAL (signal_id),
            INDEX IDX_WATCH_ALERT_HISTORY (watch_id, created_at),
            INDEX IDX_WATCH_ALERT_DELIVERY (status, created_at),
            INDEX IDX_WATCH_ALERT_DEDUP (dedup_until),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE watch_alert ADD CONSTRAINT FK_WATCH_ALERT_WATCH FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE watch_alert ADD CONSTRAINT FK_WATCH_ALERT_SIGNAL FOREIGN KEY (signal_id) REFERENCES watch_signal (id) ON DELETE CASCADE');

        $this->addSql("CREATE TABLE watch_digest (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            watch_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            window_start DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            window_end DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            scheduled_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            timezone VARCHAR(64) NOT NULL,
            status VARCHAR(16) NOT NULL,
            summary LONGTEXT DEFAULT NULL,
            signal_ids JSON NOT NULL,
            checksum VARCHAR(64) DEFAULT NULL,
            delivered_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            UNIQUE INDEX UNIQ_WATCH_DIGEST_WINDOW (watch_id, window_start, window_end),
            INDEX IDX_WATCH_DIGEST_DELIVERY (status, scheduled_at),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE watch_digest ADD CONSTRAINT FK_WATCH_DIGEST_WATCH FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE');

        $this->addSql("CREATE TABLE watch_feedback (
            id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            watch_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            signal_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            alert_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)',
            user_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)',
            type VARCHAR(24) NOT NULL,
            comment LONGTEXT DEFAULT NULL,
            created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
            UNIQUE INDEX UNIQ_WATCH_FEEDBACK_SIGNAL_USER (signal_id, user_id),
            INDEX IDX_WATCH_FEEDBACK_HISTORY (watch_id, created_at),
            INDEX IDX_WATCH_FEEDBACK_ALERT (alert_id),
            INDEX IDX_WATCH_FEEDBACK_USER (user_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE watch_feedback ADD CONSTRAINT FK_WATCH_FEEDBACK_WATCH FOREIGN KEY (watch_id) REFERENCES watch (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE watch_feedback ADD CONSTRAINT FK_WATCH_FEEDBACK_SIGNAL FOREIGN KEY (signal_id) REFERENCES watch_signal (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE watch_feedback ADD CONSTRAINT FK_WATCH_FEEDBACK_ALERT FOREIGN KEY (alert_id) REFERENCES watch_alert (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE watch_feedback ADD CONSTRAINT FK_WATCH_FEEDBACK_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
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
