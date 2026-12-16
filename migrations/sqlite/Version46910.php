<?php

declare(strict_types=1);

namespace Migrations\Sqlite;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Migrations\MySql\Version46910 as Same;

require_once __DIR__ . '/../mysql/Version46910.php';

/**
 * « Projets », what lots 1 and 3 left in the base: see the MySQL migration of the same number. SQLite cannot drop a
 * column a foreign key holds, so `client_presentation_recipient.contact_id` stays there, empty, read by nothing.
 */
final class Version46910 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move the old client fields into the summary; drop them, the folder budget, the contacts and dead records.';
    }

    public function up(Schema $schema): void
    {
        Same::moveFacts($this->connection, $schema, fn (string $sql, array $params) => $this->addSql($sql, $params));
        if ($schema->hasTable('work_folder')) {
            foreach ([...array_keys(Same::FACTS), 'monthly_credit_budget'] as $column) {
                if ($schema->getTable('work_folder')->hasColumn($column)) {
                    $this->addSql('ALTER TABLE work_folder DROP COLUMN ' . $column);
                }
            }
        }
        if ($schema->hasTable('client_presentation_recipient') && $schema->getTable('client_presentation_recipient')->hasColumn('contact_id')) {
            $this->addSql('UPDATE client_presentation_recipient SET contact_id = NULL');
        }
        if ($schema->hasTable('work_folder_contact')) {
            $this->addSql('DROP TABLE work_folder_contact');
        }
        Same::dropDeadRecords($schema, fn (string $sql, array $params) => $this->addSql($sql, $params));
    }

    public function down(Schema $schema): void
    {
    }
}
