<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                'ALTER TABLE editor_document_revision ADD document_file_id BINARY(16) DEFAULT NULL, '
                . 'ADD INDEX IDX_EDITOR_REVISION_FILE (document_file_id), '
                . 'ADD CONSTRAINT FK_EDITOR_REVISION_FILE FOREIGN KEY (document_file_id) '
                . 'REFERENCES file (id) ON DELETE SET NULL'
            );
        }
    }

    public function down(Schema $schema): void
    {
        if (
            $schema->hasTable('editor_document_revision')
            && $schema->getTable('editor_document_revision')->hasColumn('document_file_id')
        ) {
            $this->addSql(
                'ALTER TABLE editor_document_revision DROP FOREIGN KEY FK_EDITOR_REVISION_FILE, '
                . 'DROP INDEX IDX_EDITOR_REVISION_FILE, DROP COLUMN document_file_id'
            );
        }
    }
}
