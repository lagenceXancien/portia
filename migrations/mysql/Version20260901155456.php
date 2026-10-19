<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Input media on generations.
 *
 * `library_item_input_file` holds the reference images and keyframes a
 * generation was made from, as real file rows, so they resolve and are cleaned
 * up the same way output files already are. `file.meta` is free-form
 * bookkeeping per file -- the original client filename and sniffed mime type
 * live there rather than in columns of their own.
 */
final class Version20260901155456 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Input media on generations';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            CREATE TABLE library_item_input_file (library_item_id BINARY(16) NOT NULL, file_id BINARY(16) NOT NULL, INDEX IDX_8DC2C2E868AEEA6E (library_item_id), INDEX IDX_8DC2C2E893CB796C (file_id), PRIMARY KEY(library_item_id, file_id)) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item_input_file ADD CONSTRAINT FK_8DC2C2E868AEEA6E FOREIGN KEY (library_item_id) REFERENCES library_item (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item_input_file ADD CONSTRAINT FK_8DC2C2E893CB796C FOREIGN KEY (file_id) REFERENCES file (id) ON DELETE CASCADE
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file ADD meta JSON DEFAULT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item_input_file DROP FOREIGN KEY FK_8DC2C2E868AEEA6E
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE library_item_input_file DROP FOREIGN KEY FK_8DC2C2E893CB796C
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE library_item_input_file
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE file DROP meta
        SQL);
    }
}
