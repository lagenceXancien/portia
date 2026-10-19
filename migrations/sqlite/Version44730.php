<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44730 extends AbstractMigration
{
    public function getDescription(): string { return 'Persists supervisable watch worker heartbeats.'; }
    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch_worker_heartbeat')) { return; }
        $this->addSql('CREATE TABLE watch_worker_heartbeat (id BLOB NOT NULL PRIMARY KEY, worker_name VARCHAR(96) NOT NULL, task_queue VARCHAR(128) NOT NULL, status VARCHAR(16) NOT NULL, metadata JSON NOT NULL, last_seen_at DATETIME NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WATCH_WORKER_NAME ON watch_worker_heartbeat (worker_name)');
        $this->addSql('CREATE INDEX IDX_WATCH_WORKER_LAST_SEEN ON watch_worker_heartbeat (last_seen_at)');
    }
    public function down(Schema $schema): void { if ($schema->hasTable('watch_worker_heartbeat')) { $this->addSql('DROP TABLE watch_worker_heartbeat'); } }
}
