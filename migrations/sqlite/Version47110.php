<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Plusieurs bibliothèques SharePoint par site (AX Brain et SharePoint, lot 2). */
final class Version47110 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Plusieurs bibliothèques SharePoint par site.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_drive_selection')) {
            return;
        }
        $table = $schema->getTable('sharepoint_drive_selection');
        if (!$table->hasIndex('IDX_SP_DRIVE_SITE')) {
            $this->addSql('CREATE INDEX IDX_SP_DRIVE_SITE ON sharepoint_drive_selection (site_connection_id)');
        }
        if (!$table->hasIndex('UNIQ_SP_DRIVE_SITE_DRIVE')) {
            $this->addSql(
                'CREATE UNIQUE INDEX UNIQ_SP_DRIVE_SITE_DRIVE'
                . ' ON sharepoint_drive_selection (site_connection_id, drive_id)',
            );
        }
        if ($table->hasIndex('UNIQ_SP_DRIVE_SITE')) {
            $this->addSql('DROP INDEX UNIQ_SP_DRIVE_SITE');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_drive_selection')) {
            return;
        }
        $this->addSql('CREATE UNIQUE INDEX UNIQ_SP_DRIVE_SITE ON sharepoint_drive_selection (site_connection_id)');
        $this->addSql('DROP INDEX UNIQ_SP_DRIVE_SITE_DRIVE');
        $this->addSql('DROP INDEX IDX_SP_DRIVE_SITE');
    }
}
