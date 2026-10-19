<?php

declare(strict_types=1);

namespace Migrations\MySql;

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
                id BINARY(16) NOT NULL,
                date DATE NOT NULL,
                name VARCHAR(32) NOT NULL,
                module VARCHAR(16) NOT NULL,
                attribute VARCHAR(64) NOT NULL,
                metric INT NOT NULL,
                INDEX IDX_F09E927AAA9E377A5E237E06 (date, name),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('product_event')) {
            $this->addSql('DROP TABLE product_event');
        }
    }
}
