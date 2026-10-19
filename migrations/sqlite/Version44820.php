<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version44820 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the anonymous daily product-event aggregates of B9.1.';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('product_event')) {
            return;
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE product_event (
                id BLOB NOT NULL,
                date DATE NOT NULL,
                name VARCHAR(32) NOT NULL,
                module VARCHAR(16) NOT NULL,
                attribute VARCHAR(64) NOT NULL,
                metric INTEGER NOT NULL,
                PRIMARY KEY(id)
            )
            SQL);

        $this->addSql(
            'CREATE INDEX IDX_F09E927AAA9E377A5E237E06 ON product_event (date, name)'
        );
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('product_event')) {
            $this->addSql('DROP TABLE product_event');
        }
    }
}
