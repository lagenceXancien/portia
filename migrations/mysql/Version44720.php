<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Migrations\LegacyWebMonitorMigrator;

require_once __DIR__ . '/../LegacyWebMonitorMigrator.php';

final class Version44720 extends AbstractMigration
{
    public function getDescription(): string { return 'Migrates legacy web monitors to native watches without enabling a second scheduler.'; }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('watch') || !$schema->hasTable('web_monitor')) { return; }
        $this->addSql("ALTER TABLE watch ADD legacy_web_monitor_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid_binary)'");
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_LEGACY_MONITOR ON watch (legacy_web_monitor_id)');
    }

    public function postUp(Schema $schema): void
    {
        if ($schema->hasTable('watch') && $schema->hasTable('web_monitor')) {
            (new LegacyWebMonitorMigrator())->migrate($this->connection);
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('watch') || !$schema->getTable('watch')->hasColumn('legacy_web_monitor_id')) { return; }
        $this->addSql('DROP INDEX UNIQ_WATCH_LEGACY_MONITOR ON watch');
        $this->addSql('ALTER TABLE watch DROP legacy_web_monitor_id');
    }
}
