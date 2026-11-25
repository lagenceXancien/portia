<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Plusieurs bibliothèques SharePoint par site (AX Brain et SharePoint, lot 2).
 * L'unicité passe du site au couple site + bibliothèque ; l'index composé
 * est créé avant de retirer l'ancien, qui portait la clé étrangère du site.
 */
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
            // Carries the site's foreign key once the unique index on the site alone is gone.
            $this->addSql('ALTER TABLE sharepoint_drive_selection ADD INDEX IDX_SP_DRIVE_SITE (site_connection_id)');
        }
        if (!$table->hasIndex('UNIQ_SP_DRIVE_SITE_DRIVE')) {
            $this->addSql(
                'ALTER TABLE sharepoint_drive_selection'
                . ' ADD UNIQUE INDEX UNIQ_SP_DRIVE_SITE_DRIVE (site_connection_id, drive_id)',
            );
        }
        if ($table->hasIndex('UNIQ_SP_DRIVE_SITE')) {
            $this->addSql('ALTER TABLE sharepoint_drive_selection DROP INDEX UNIQ_SP_DRIVE_SITE');
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('sharepoint_drive_selection')) {
            return;
        }
        $this->addSql(
            'ALTER TABLE sharepoint_drive_selection ADD UNIQUE INDEX UNIQ_SP_DRIVE_SITE (site_connection_id)',
        );
        $this->addSql('ALTER TABLE sharepoint_drive_selection DROP INDEX UNIQ_SP_DRIVE_SITE_DRIVE');
        $this->addSql('ALTER TABLE sharepoint_drive_selection DROP INDEX IDX_SP_DRIVE_SITE');
    }
}
