<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44740 extends AbstractMigration
{
    public function getDescription(): string { return 'Tracks 24-month retention of watch pipeline artifacts.'; }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('watch_run')) { return; }
        $table = $schema->getTable('watch_run');
        if ($table->hasColumn('pipeline_artifacts_deleted_at')) { return; }
        $this->addSql("ALTER TABLE watch_run ADD pipeline_artifacts_deleted_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)'");
        $this->addSql('CREATE INDEX IDX_WATCH_RUN_ARTIFACT_RETENTION ON watch_run (pipeline_artifacts_deleted_at, completed_at)');
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('watch_run')) { return; }
        $table = $schema->getTable('watch_run');
        if (!$table->hasColumn('pipeline_artifacts_deleted_at')) { return; }
        $this->addSql('DROP INDEX IDX_WATCH_RUN_ARTIFACT_RETENTION ON watch_run');
        $this->addSql('ALTER TABLE watch_run DROP pipeline_artifacts_deleted_at');
    }
}
