<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44730 extends AbstractMigration
{
    public function getDescription(): string { return 'Persists supervisable watch worker heartbeats.'; }
    public function up(Schema $schema): void
    {
        if ($schema->hasTable('watch_worker_heartbeat')) { return; }
        $this->addSql("CREATE TABLE watch_worker_heartbeat (id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid_binary)', worker_name VARCHAR(96) NOT NULL, task_queue VARCHAR(128) NOT NULL, status VARCHAR(16) NOT NULL, metadata JSON NOT NULL, last_seen_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', UNIQUE INDEX UNIQ_WATCH_WORKER_NAME (worker_name), INDEX IDX_WATCH_WORKER_LAST_SEEN (last_seen_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
    }
    public function down(Schema $schema): void { if ($schema->hasTable('watch_worker_heartbeat')) { $this->addSql('DROP TABLE watch_worker_heartbeat'); } }
}
