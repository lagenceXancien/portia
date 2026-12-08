<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Domain\MissionException;
use AgentWork\Application\MissionTools;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\{ProcessSteps, TaskNotices};
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Verrou 2 (07/12): an Agent in a process hands its results on by name, each checked against what is expected. */
final class MissionResultsTest extends TestCase
{
    private const GIVES = [
        ['label' => 'Statut', 'type' => 'choice', 'options' => ['Gagné', 'Perdu']],
        ['label' => 'Relancer', 'type' => 'yesno'],
        ['label' => 'Échéance', 'type' => 'date'],
        ['label' => 'Raison', 'type' => 'text'],
    ];

    public function testAResultIsKeptOnlyWhenItIsWhatTheProcessExpects(): void
    {
        $tool = MissionTools::results(self::GIVES);
        self::assertSame(['Statut', 'Relancer', 'Échéance', 'Raison'], $tool['parameters']['properties']['results']['items']['properties']['name']['enum']);
        self::assertStringContainsString('Statut : exactement l\'un de : Gagné | Perdu', $tool['description']);

        self::assertSame(
            ['Statut' => 'Perdu', 'Relancer' => 'no', 'Échéance' => '2027-03-01', 'Raison' => 'Budget gelé'],
            MissionTools::handedOn(self::GIVES, ['results' => [
                ['name' => 'Statut', 'value' => 'Perdu'], ['name' => 'Relancer', 'value' => 'Non'],
                ['name' => 'Échéance', 'value' => '2027-03-01'], ['name' => 'Raison', 'value' => ' Budget gelé '],
            ]]),
        );
        foreach ([['Statut', 'perdu'], ['Relancer', 'peut-être'], ['Échéance', '01/03/2027'], ['Raison', ' '], ['Montant', '5']] as [$name, $value]) {
            try {
                MissionTools::handedOn(self::GIVES, ['results' => [['name' => $name, 'value' => $value]]]);
                self::fail($name . ' : ' . $value);
            } catch (MissionException $refused) {
                self::assertSame(422, $refused->httpStatus);
            }
        }
    }

    public function testTheStepKeepsTheLastValueGivenForEachResult(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Prospect', $owner);
        $steps = new ProcessSteps(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
        );
        $ws = (string) $workspace->getId();
        $mission = $store->create('mission', $ws, (string) $owner->getId(), 'm', ['created_by_trigger' => 'process', 'gives' => self::GIVES], status: 'succeeded');
        $given = static fn (string $key, array $values, string $status = 'done'): array => $store->create('operation', $ws, (string) $owner->getId(), $key, [
            'name' => MissionTools::RESULTS,
            'result' => ['output' => json_encode(['handed_on' => $values], JSON_UNESCAPED_UNICODE)],
        ], $mission['id'], $status);
        $given('o1', ['Statut' => 'Gagné', 'Raison' => 'Signé']);
        sleep(1);
        $given('o2', ['Statut' => 'Perdu']);
        $given('o3', ['Raison' => 'Refusé'], 'failed');
        $node = ['id' => 'q', 'type' => 'agent', 'config' => ['agent_id' => 'a', 'prompt' => 'Qualifie.', 'gives' => self::GIVES]];

        self::assertSame([
            self::GIVES[0] + ['value' => 'Perdu'],
            self::GIVES[3] + ['value' => 'Signé'],
        ], $steps->handedOn($node, ['mission_id' => $mission['id']], $folder));
        self::assertSame([], $steps->handedOn(['type' => 'agent', 'config' => []], ['mission_id' => $mission['id']], $folder));
    }

    /** Recette 08/12: « Devis (document) » given as a sentence; the attachment needs the document deposited. */
    public function testADocumentResultIsTheDocumentTheAgentDeposited(): void
    {
        $id = '01a2565a-256e-71e5-b31e-5da777f35454';
        $operations = [
            ['status' => 'done', 'payload' => ['name' => MissionTools::RESULTS, 'result' => ['output' => json_encode(['handed_on' => [
                'Devis (document)' => 'Devis V1 : 1 055 000 FCFA HT', 'Montant' => '1 055 000',
            ]])]]],
            ['status' => 'done', 'payload' => ['name' => 'deposit_deliverable', 'result' => ['output' => json_encode(['deposited' => 'devis.md', 'document_id' => $id])]]],
        ];

        self::assertSame(['Devis (document)' => $id, 'Montant' => '1 055 000'], MissionTools::resultsOf($operations));
        // An id given by the Agent stays; with nothing deposited, the words stay.
        $operations[0]['payload']['result']['output'] = json_encode(['handed_on' => ['Devis (document)' => '01a25600-0000-7000-8000-000000000001']]);
        self::assertSame(['Devis (document)' => '01a25600-0000-7000-8000-000000000001'], MissionTools::resultsOf($operations));
        self::assertSame(['Devis (document)' => '01a25600-0000-7000-8000-000000000001'], MissionTools::resultsOf([$operations[0]]));
    }
}
