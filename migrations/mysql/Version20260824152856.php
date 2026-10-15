<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260824152856 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Convert Coder code_document library items into Writer documents';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE library_item SET discr = 'document' WHERE discr = 'code_document'
        SQL);
    }

    public function down(Schema $schema): void
    {
        // Irreversible: former code documents cannot be distinguished from Writer documents.
    }
}
