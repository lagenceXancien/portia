<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version46300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retain the verified source quotation for each watch signal.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE watch_signal ADD source_quote LONGTEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE watch_signal DROP COLUMN source_quote');
    }
}
