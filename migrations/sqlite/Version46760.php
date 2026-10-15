<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Migrations\MySql\Version46760 as Rates;

// Migrations are loaded by folder, not autoloaded: the prices live in the MySQL one.
require_once __DIR__ . '/../mysql/Version46760.php';

/** Same prices as the MySQL migration (12/10); json_insert keeps a price already set. */
final class Version46760 extends AbstractMigration
{
    public function getDescription(): string { return 'Price the image and video models opened on 12/10.'; }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('option')) {
            return;
        }

        $paths = [];
        foreach (Rates::RATES as $key => $rate) {
            $paths[] = "'$.\"" . $key . "\"', " . $rate;
        }

        $this->addSql("UPDATE `option` SET value = json_insert(value, " . implode(', ', $paths) . ") "
            . "WHERE `key` = 'credit_rate' AND json_valid(value)");
    }

    public function down(Schema $schema): void
    {
    }
}
