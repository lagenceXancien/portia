<?php

declare(strict_types=1);

namespace Migrations\MySql;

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

        $this->addSql('ALTER TABLE watch ADD next_digest_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE INDEX IDX_WATCH_DIGEST_SCHEDULING ON watch (digest_enabled, next_digest_at)');
        $this->addSql('UPDATE watch SET next_digest_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE digest_enabled = 1 AND status = \'active\'');

        $this->addSql('DROP INDEX UNIQ_WATCH_ALERT_SEMANTIC ON watch_alert');
        $this->addSql('CREATE INDEX IDX_WATCH_ALERT_SEMANTIC ON watch_alert (watch_id, semantic_key)');

        $this->addSql('ALTER TABLE watch_digest ADD channels JSON DEFAULT NULL, ADD delivery_state JSON DEFAULT NULL');
        $this->addSql("UPDATE watch_digest SET channels = JSON_ARRAY('internal', 'email'), delivery_state = JSON_OBJECT() WHERE channels IS NULL OR delivery_state IS NULL");
        $this->addSql('ALTER TABLE watch_digest MODIFY channels JSON NOT NULL, MODIFY delivery_state JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('watch')) {
            return;
        }

        $this->addSql('DROP INDEX IDX_WATCH_DIGEST_SCHEDULING ON watch');
        $this->addSql('ALTER TABLE watch DROP next_digest_at');
        $this->addSql('DROP INDEX IDX_WATCH_ALERT_SEMANTIC ON watch_alert');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_ALERT_SEMANTIC ON watch_alert (watch_id, semantic_key)');
        $this->addSql('ALTER TABLE watch_digest DROP channels, DROP delivery_state');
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
