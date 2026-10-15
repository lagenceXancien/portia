<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version45900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Removes the mandatory local file copy from SharePoint RAG provenance.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('sharepoint_document_provenance');
        if (!$table->hasColumn('source_name')) {
            $this->addSql("ALTER TABLE sharepoint_document_provenance ADD source_name VARCHAR(255) NOT NULL DEFAULT 'Source SharePoint' AFTER item_id");
            $this->addSql("UPDATE sharepoint_document_provenance p LEFT JOIN data_unit d ON d.id = p.data_unit_id SET p.source_name = COALESCE(NULLIF(d.title, ''), 'Source SharePoint')");
        }
        $this->addSql('ALTER TABLE sharepoint_document_provenance DROP FOREIGN KEY FK_SP_PROV_UNIT');
        $this->addSql('ALTER TABLE sharepoint_document_provenance MODIFY data_unit_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE sharepoint_document_provenance ADD CONSTRAINT FK_SP_PROV_UNIT FOREIGN KEY(data_unit_id) REFERENCES data_unit(id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'SharePoint documents created after this migration deliberately have no local data unit.');
    }
}
