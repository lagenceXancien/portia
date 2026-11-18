<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Migrations\MySql\Version46990 as Replacements;

// Migrations are loaded by folder, not autoloaded: the prices live in the MySQL one.
require_once __DIR__ . '/../mysql/Version46990.php';

/** Same prices and plans as the MySQL migration (10/11); json_insert keeps what is already set. */
final class Version46990 extends AbstractMigration
{
    public function getDescription(): string { return 'Price and grant the replacements of the OpenAI transcription models.'; }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('option')) {
            $paths = [];
            foreach (Replacements::RATES as $key => $rate) {
                $paths[] = "'$.\"" . $key . "\"', " . $rate;
            }
            $this->addSql("UPDATE `option` SET value = json_insert(value, " . implode(', ', $paths) . ") "
                . "WHERE `key` = 'credit_rate' AND json_valid(value)");
        }

        foreach (['plan', 'plan_snapshot'] as $table) {
            if (!$schema->hasTable($table)) {
                continue;
            }
            foreach (Replacements::GRANTS as $new => $old) {
                $this->addSql("UPDATE `$table` SET config = json_insert(config, '$.models.\"$new\"', json('true')) "
                    . "WHERE json_valid(config) AND json_extract(config, '$.models.\"$old\"') = 1");
            }
        }
    }

    public function down(Schema $schema): void
    {
    }
}
