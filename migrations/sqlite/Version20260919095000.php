<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260919095000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store additional image outputs without changing existing generation covers';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('library_image_output_file')) {
            return;
        }
        $this->addSql('CREATE TABLE library_image_output_file (
            library_item_id BLOB NOT NULL,
            file_id BLOB NOT NULL,
            PRIMARY KEY(library_item_id, file_id),
            CONSTRAINT FK_IMAGE_OUTPUT_ITEM FOREIGN KEY (library_item_id) REFERENCES library_item (id) ON DELETE CASCADE,
            CONSTRAINT FK_IMAGE_OUTPUT_FILE FOREIGN KEY (file_id) REFERENCES file (id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_IMAGE_OUTPUT_FILE ON library_image_output_file (file_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing this table would orphan additional generated images.');
    }
}
