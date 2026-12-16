<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * « Projets », what lots 1 and 3 left in the base (decision of 20/11: they go). The three fields of the old client
 * folders (sector, website, main need) leave their columns for the project's « Bon à savoir », which the AI reads:
 * nothing written there is lost. The monthly budget of a folder, its contacts and the link of a presentation to a
 * contact, and the records of the folder statuses and budget alerts, read by nothing, go.
 */
final class Version46910 extends AbstractMigration
{
    public const FACTS = ['client_industry' => 'Secteur', 'client_website' => 'Site web', 'client_primary_need' => 'Besoin principal'];
    public const DEAD_RECORDS = ['folder_budget_alert', 'folder_stage', 'folder_status_list'];

    public function getDescription(): string
    {
        return 'Move the old client fields into the summary; drop them, the folder budget, the contacts and dead records.';
    }

    public function up(Schema $schema): void
    {
        self::moveFacts($this->connection, $schema, fn (string $sql, array $params) => $this->addSql($sql, $params));
        if ($schema->hasTable('work_folder')) {
            foreach ([...array_keys(self::FACTS), 'monthly_credit_budget'] as $column) {
                if ($schema->getTable('work_folder')->hasColumn($column)) {
                    $this->addSql('ALTER TABLE work_folder DROP ' . $column);
                }
            }
        }
        if ($schema->hasTable('client_presentation_recipient') && $schema->getTable('client_presentation_recipient')->hasColumn('contact_id')) {
            $recipient = $schema->getTable('client_presentation_recipient');
            foreach ($recipient->getForeignKeys() as $key) {
                if ($key->getLocalColumns() === ['contact_id']) {
                    $this->addSql('ALTER TABLE client_presentation_recipient DROP FOREIGN KEY ' . $key->getName());
                }
            }
            foreach ($recipient->getIndexes() as $index) {
                if ($index->getColumns() === ['contact_id']) {
                    $this->addSql('DROP INDEX ' . $index->getName() . ' ON client_presentation_recipient');
                }
            }
            $this->addSql('ALTER TABLE client_presentation_recipient DROP contact_id');
        }
        if ($schema->hasTable('work_folder_contact')) {
            $this->addSql('DROP TABLE work_folder_contact');
        }
        self::dropDeadRecords($schema, fn (string $sql, array $params) => $this->addSql($sql, $params));
    }

    public function down(Schema $schema): void
    {
    }

    /** Each folder that has one of the old fields gets them at the end of its summary, as the AI read them. */
    public static function moveFacts(Connection $db, Schema $schema, callable $sql): void
    {
        if (!$schema->hasTable('work_folder')) {
            return;
        }
        $columns = array_values(array_filter(array_keys(self::FACTS), static fn (string $column): bool => $schema->getTable('work_folder')->hasColumn($column)));
        if ($columns === []) {
            return;
        }
        $filled = implode(' OR ', array_map(static fn (string $column): string => "COALESCE($column, '') <> ''", $columns));
        foreach ($db->fetchAllAssociative('SELECT id, summary, ' . implode(', ', $columns) . ' FROM work_folder WHERE ' . $filled) as $row) {
            $sql('UPDATE work_folder SET summary = ? WHERE id = ?', [self::summaryWithFacts($row), $row['id']]);
        }
    }

    /** @param array<string, mixed> $row */
    public static function summaryWithFacts(array $row): string
    {
        $lines = [];
        foreach (self::FACTS as $column => $label) {
            $value = trim((string) ($row[$column] ?? ''));
            if ($value !== '') {
                $lines[] = $label . ' : ' . $value;
            }
        }
        $summary = trim((string) ($row['summary'] ?? ''));

        return trim($summary . ($summary !== '' ? "\n\n" : '') . implode("\n", $lines));
    }

    public static function dropDeadRecords(Schema $schema, callable $sql): void
    {
        if ($schema->hasTable('agent_work_record')) {
            $sql('DELETE FROM agent_work_record WHERE kind IN (?, ?, ?)', self::DEAD_RECORDS);
        }
    }
}
