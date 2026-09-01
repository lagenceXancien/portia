<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version40200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Normalize nullable preset settings JSON payloads';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE preset
            SET settings = JSON_ARRAY()
            WHERE settings IS NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE preset
            SET settings = NULL
            WHERE JSON_LENGTH(settings) = 0
        SQL);
    }
}
