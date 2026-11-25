<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Ranger dans SharePoint » (24/11): a write remembers its library and may go to a
 * folder chosen in it, outside any binding; a Projet remembers its default
 * SharePoint folder. Nothing is imported or copied.
 */
final class Version47120 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'SharePoint writes to a chosen folder of a library; default SharePoint folder of a project.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('sharepoint_write_operation')
            && !$schema->getTable('sharepoint_write_operation')->hasColumn('drive_selection_id')) {
            $this->addSql('ALTER TABLE sharepoint_write_operation ADD drive_selection_id BINARY(16) DEFAULT NULL AFTER binding_id, MODIFY binding_id BINARY(16) DEFAULT NULL');
            $this->addSql('UPDATE sharepoint_write_operation o JOIN sharepoint_binding b ON b.id = o.binding_id SET o.drive_selection_id = b.drive_selection_id');
            $this->addSql('ALTER TABLE sharepoint_write_operation ADD CONSTRAINT FK_SP_WRITE_DRIVE FOREIGN KEY (drive_selection_id) REFERENCES sharepoint_drive_selection (id) ON DELETE CASCADE');
            $this->addSql('CREATE INDEX IDX_SP_WRITE_DRIVE ON sharepoint_write_operation (drive_selection_id)');
        }
        if (!$schema->hasTable('sharepoint_filing_default')) {
            $this->addSql("CREATE TABLE sharepoint_filing_default (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, work_folder_id BINARY(16) NOT NULL, drive_selection_id BINARY(16) NOT NULL, folder_item_id VARCHAR(255) COLLATE utf8mb4_bin NOT NULL, display_path VARCHAR(1024) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(id), UNIQUE INDEX UNIQ_SP_FILING_DEFAULT_FOLDER(work_folder_id), INDEX IDX_SP_FILING_DEFAULT_DRIVE(drive_selection_id), CONSTRAINT FK_SP_FILING_DEFAULT_WORKSPACE FOREIGN KEY(workspace_id) REFERENCES workspace(id) ON DELETE CASCADE, CONSTRAINT FK_SP_FILING_DEFAULT_FOLDER FOREIGN KEY(work_folder_id) REFERENCES work_folder(id) ON DELETE CASCADE, CONSTRAINT FK_SP_FILING_DEFAULT_DRIVE FOREIGN KEY(drive_selection_id) REFERENCES sharepoint_drive_selection(id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE=InnoDB");
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('sharepoint_filing_default')) {
            $this->addSql('DROP TABLE sharepoint_filing_default');
        }
        if ($schema->hasTable('sharepoint_write_operation')
            && $schema->getTable('sharepoint_write_operation')->hasColumn('drive_selection_id')) {
            $this->addSql('DELETE FROM sharepoint_write_operation WHERE binding_id IS NULL');
            $this->addSql('ALTER TABLE sharepoint_write_operation DROP FOREIGN KEY FK_SP_WRITE_DRIVE');
            $this->addSql('DROP INDEX IDX_SP_WRITE_DRIVE ON sharepoint_write_operation');
            $this->addSql('ALTER TABLE sharepoint_write_operation DROP drive_selection_id, MODIFY binding_id BINARY(16) NOT NULL');
        }
    }
}
