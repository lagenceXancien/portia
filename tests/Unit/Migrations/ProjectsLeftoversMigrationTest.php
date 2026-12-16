<?php

declare(strict_types=1);

namespace Tests\Unit\Migrations;

use Doctrine\DBAL\DriverManager;
use Migrations\MySql\Version46910 as MySqlVersion;
use Migrations\Sqlite\Version46910;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** What lots 1 and 3 of « Projets » left in the base goes (20/11); the old client fields first move into the summary. */
final class ProjectsLeftoversMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version46910.php';
    }

    public function testTheOldClientFieldsJoinTheSummaryBeforeTheyGo(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE work_folder (id BLOB PRIMARY KEY, summary TEXT, client_website TEXT, client_industry TEXT, client_primary_need TEXT, monthly_credit_budget NUMERIC(23, 2))');
        $db->executeStatement('CREATE TABLE work_folder_contact (id BLOB PRIMARY KEY, folder_id BLOB)');
        $db->executeStatement('CREATE TABLE client_presentation_recipient (id BLOB PRIMARY KEY, contact_id BLOB DEFAULT NULL, FOREIGN KEY (contact_id) REFERENCES work_folder_contact (id) ON DELETE SET NULL)');
        $db->executeStatement('CREATE TABLE agent_work_record (id TEXT PRIMARY KEY, kind TEXT)');
        $db->insert('work_folder', ['id' => 'a', 'summary' => 'Client assurance.', 'client_industry' => 'Assurance', 'client_website' => 'https://a.example']);
        $db->insert('work_folder', ['id' => 'b', 'summary' => null, 'client_primary_need' => 'Une charte claire.']);
        $db->insert('work_folder', ['id' => 'c', 'summary' => 'Rien à ajouter.']);
        $db->insert('work_folder_contact', ['id' => 'k', 'folder_id' => 'a']);
        $db->insert('client_presentation_recipient', ['id' => 'r', 'contact_id' => 'k']);
        foreach (['folder_stage', 'folder_budget_alert', 'folder_status_list', 'process_run'] as $i => $kind) {
            $db->insert('agent_work_record', ['id' => (string) $i, 'kind' => $kind]);
        }

        $migration = new Version46910($db, new NullLogger());
        $migration->up($db->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement(), $query->getParameters());
        }

        self::assertSame([
            'a' => "Client assurance.\n\nSecteur : Assurance\nSite web : https://a.example",
            'b' => 'Besoin principal : Une charte claire.',
            'c' => 'Rien à ajouter.',
        ], $db->fetchAllKeyValue('SELECT id, summary FROM work_folder ORDER BY id'));
        $columns = array_keys($db->createSchemaManager()->listTableColumns('work_folder'));
        self::assertSame(['id', 'summary'], $columns);
        self::assertFalse($db->createSchemaManager()->tablesExist(['work_folder_contact']));
        self::assertNull($db->fetchOne('SELECT contact_id FROM client_presentation_recipient'));
        self::assertSame(['process_run'], $db->fetchFirstColumn('SELECT kind FROM agent_work_record'));
    }

    public function testASummaryWithoutFactsStaysAsItIs(): void
    {
        self::assertSame('Déjà là.', MySqlVersion::summaryWithFacts(['summary' => ' Déjà là. ', 'client_website' => '  ']));
    }
}
