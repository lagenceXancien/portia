<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version42000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add notifications_enabled and last_notified_at to learning_goals for daily Coach email notifications';
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof SQLitePlatform || !$schema->hasTable('learning_goals')) {
            return;
        }

        $this->addSql('ALTER TABLE learning_goals ADD COLUMN notifications_enabled BOOLEAN NOT NULL DEFAULT 1');
        $this->addSql('ALTER TABLE learning_goals ADD COLUMN last_notified_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // SQLite cannot reliably drop columns across all supported versions.
    }
}
