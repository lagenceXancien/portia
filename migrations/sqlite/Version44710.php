<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44710 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Schedules timezone-aware watch digests and records idempotent per-channel deliveries.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('watch')) {
            return;
        }

        $this->addSql('ALTER TABLE watch ADD COLUMN next_digest_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_WATCH_DIGEST_SCHEDULING ON watch (digest_enabled, next_digest_at)');
        $this->addSql("UPDATE watch SET next_digest_at = datetime('now', '+1 day') WHERE digest_enabled = 1 AND status = 'active'");

        $this->addSql('DROP INDEX UNIQ_WATCH_ALERT_SEMANTIC');
        $this->addSql('CREATE INDEX IDX_WATCH_ALERT_SEMANTIC ON watch_alert (watch_id, semantic_key)');

        $this->addSql("ALTER TABLE watch_digest ADD COLUMN channels JSON NOT NULL DEFAULT '[\"internal\",\"email\"]'");
        $this->addSql("ALTER TABLE watch_digest ADD COLUMN delivery_state JSON NOT NULL DEFAULT '{}'");
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('watch')) {
            return;
        }

        $this->addSql('DROP INDEX IDX_WATCH_DIGEST_SCHEDULING');
        $this->addSql('ALTER TABLE watch DROP COLUMN next_digest_at');
        $this->addSql('DROP INDEX IDX_WATCH_ALERT_SEMANTIC');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_ALERT_SEMANTIC ON watch_alert (watch_id, semantic_key)');
        $this->addSql('ALTER TABLE watch_digest DROP COLUMN channels');
        $this->addSql('ALTER TABLE watch_digest DROP COLUMN delivery_state');
    }

    public function postUp(Schema $schema): void
    {
        foreach ($this->connection->fetchAllAssociative("SELECT id, timezone, digest_time FROM watch WHERE digest_enabled = 1 AND status = 'active'") as $row) {
            $timezone = is_string($row['timezone'] ?? null) ? $row['timezone'] : 'UTC';
            $time = is_string($row['digest_time'] ?? null) ? $row['digest_time'] : '08:00';
            try {
                $zone = new DateTimeZone($timezone);
            } catch (\Throwable) {
                $zone = new DateTimeZone('UTC');
            }
            [$hour, $minute] = array_map('intval', explode(':', $time));
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $candidate = $now->setTimezone($zone)->setTime($hour, $minute);
            if ($candidate <= $now) {
                $candidate = $candidate->modify('+1 day');
            }
            $this->connection->executeStatement(
                'UPDATE watch SET next_digest_at = ? WHERE id = ?',
                [$candidate->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $row['id']],
                [ParameterType::STRING, ParameterType::BINARY],
            );
        }
    }
}
