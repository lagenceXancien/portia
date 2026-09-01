<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
        $this->addSql('ALTER TABLE learning_goals ADD COLUMN notifications_enabled TINYINT(1) NOT NULL DEFAULT 1, ADD COLUMN last_notified_at DATETIME NULL DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE learning_goals DROP COLUMN notifications_enabled, DROP COLUMN last_notified_at');
    }
}
