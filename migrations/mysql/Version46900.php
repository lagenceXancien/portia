<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Projets », lot 10: the old watches became Routines (Version44720 moved them, the table is empty) and a web
 * monitor no longer files into a folder (nothing ever set it); its tables and the column go.
 */
final class Version46900 extends AbstractMigration
{
    // Children before parents: feedback points at alerts and signals, documents at runs and sources, alerts at
    // signals, signals at runs, and all of them at the watch.
    private const WATCH_TABLES = [
        'watch_feedback', 'watch_document', 'watch_alert', 'watch_signal', 'watch_run', 'watch_source',
        'watch_digest', 'watch_read_state', 'watch_worker_heartbeat', 'watch',
    ];

    public function getDescription(): string
    {
        return 'Drop the old watch tables and the web monitor folder.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::WATCH_TABLES as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql('DROP TABLE ' . $table);
            }
        }
        if ($schema->hasTable('web_monitor') && $schema->getTable('web_monitor')->hasColumn('folder_id')) {
            if ($schema->getTable('web_monitor')->hasForeignKey('FK_WEB_MONITOR_FOLDER')) {
                $this->addSql('ALTER TABLE web_monitor DROP FOREIGN KEY FK_WEB_MONITOR_FOLDER');
            }
            if ($schema->getTable('web_monitor')->hasIndex('IDX_WEB_MONITOR_FOLDER')) {
                $this->addSql('DROP INDEX IDX_WEB_MONITOR_FOLDER ON web_monitor');
            }
            $this->addSql('ALTER TABLE web_monitor DROP folder_id');
        }
    }

    public function down(Schema $schema): void
    {
    }
}
