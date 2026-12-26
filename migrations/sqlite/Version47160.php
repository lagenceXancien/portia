<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version47160 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the file of each version of a document, so that a former one can be downloaded and restored.';
    }

    public function up(Schema $schema): void
    {
        if (
            $schema->hasTable('editor_document_revision')
            && !$schema->getTable('editor_document_revision')->hasColumn('document_file_id')
        ) {
            $this->addSql(
                'ALTER TABLE editor_document_revision ADD document_file_id BLOB DEFAULT NULL '
                . 'REFERENCES file (id) ON DELETE SET NULL'
            );
            $this->addSql('CREATE INDEX IDX_EDITOR_REVISION_FILE ON editor_document_revision (document_file_id)');
        }
    }

    public function down(Schema $schema): void
    {
        if (
            $schema->hasTable('editor_document_revision')
            && $schema->getTable('editor_document_revision')->hasColumn('document_file_id')
        ) {
            $this->addSql('DROP INDEX IDX_EDITOR_REVISION_FILE');
            $this->addSql('ALTER TABLE editor_document_revision DROP COLUMN document_file_id');
        }
    }
}
