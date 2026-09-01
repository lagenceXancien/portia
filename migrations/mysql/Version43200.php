<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version43200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Points existing default-theme selections to the Avatawork package.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('option')) {
            return;
        }

        $this->addSql(
            "UPDATE `option` SET value = 'avatawork/default' "
            . "WHERE `key` = 'theme' AND value LIKE '%/default' "
            . "AND value <> 'avatawork/default'"
        );
    }

    public function down(Schema $schema): void
    {
        // Package renames are intentionally not reversed.
    }
}
