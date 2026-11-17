<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Presentation\Services\FolderStages;
use Presentation\Services\FolderStatuses;
use Presentation\Services\ProcessTemplates;
use Presentation\Validation\ValidationException;

/** 17/11: one list of statuses per workspace, that every stage set lands in. */
final class FolderStatusesTest extends TestCase
{
    private const WS = 'ws-1';
    private const ME = 'user-1';

    private MissionStore $store;
    private FolderStatuses $statuses;
    private FolderStages $stages;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $this->store = new MissionStore($db);
        $this->statuses = new FolderStatuses($this->store);
        $this->stages = new FolderStages($this->store);
    }

    public function testTheListIsBuiltOnceFromTheProcessesThenTheFolders(): void
    {
        $this->store->create(ProcessTemplates::KIND, self::WS, self::ME, 'p1', [
            'name' => 'Prospect', 'stage' => 'Nouveau', 'nodes' => [['id' => 's', 'type' => 'start', 'config' => []],
                ['id' => 'e', 'type' => 'end', 'config' => ['stage' => 'Gagné']]],
            'edges' => [['from' => 's', 'to' => 'e']],
        ], null, 'active');
        // Written before the list existed, straight in the store.
        foreach (['f1' => 'Perdu – AO décliné', 'f2' => 'Devis', 'f3' => 'nouveau'] as $folder => $stage) {
            $this->store->create(FolderStages::KIND, self::WS, self::ME, 'folder-stage:' . $folder, ['stage' => $stage, 'at' => 1], $folder, 'active');
        }

        $list = $this->statuses->all(self::WS);
        $this->assertSame(['Nouveau', 'Devis', 'Gagné', 'Perdu – AO décliné'], array_column($list, 'name'));
        $this->assertSame(['gray', 'blue', 'green', 'red'], array_column($list, 'color'));
        $this->assertSame(['open', 'open', 'won', 'lost'], array_column($list, 'group'));

        $revision = $this->store->byKey(FolderStatuses::KIND, self::WS, 'folder-statuses')['revision'];
        $this->assertSame($list, $this->statuses->all(self::WS));
        $this->assertSame($revision, $this->store->byKey(FolderStatuses::KIND, self::WS, 'folder-statuses')['revision']);
    }

    public function testAStageLandsInItsStatusAndAnUnknownOneJoinsTheOpenOnes(): void
    {
        $this->place('f1', 'Gagné');
        $this->place('f2', 'Qualifié');
        $this->place('f3', '  GAGNE ');
        $this->assertSame('Gagné', $this->stageOf('f3'));

        $list = $this->statuses->all(self::WS);
        $this->assertSame(['Qualifié', 'Gagné'], array_column($list, 'name'));
        $this->place('f4', 'Rendez-vous');
        $this->assertSame(['Qualifié', 'Rendez-vous', 'Gagné'], array_column($this->statuses->all(self::WS), 'name'));
        $this->assertSame(['gray', 'blue', 'green'], array_column($this->statuses->all(self::WS), 'color'));
    }

    public function testARenameTakesTheFoldersAlongAndKeepsTheOldNameAsAlias(): void
    {
        $this->place('f1', 'Devis');
        $this->place('f1', 'Négociation');
        $this->place('f2', 'Devis');
        $list = $this->statuses->all(self::WS);
        $list[0]['name'] = 'Proposition';

        $after = $this->statuses->replace(self::WS, $list);
        $this->assertSame(['Devis'], $after[0]['aliases']);
        $this->assertSame($list[0]['id'], $after[0]['id']);
        $this->assertSame('Proposition', $this->stageOf('f2'));
        $this->assertSame('Négociation', $this->stageOf('f1'));
        // The history stays as it was.
        $this->assertSame(['Devis', 'Négociation'], array_column($this->record('f1')['history'], 'stage'));

        // A process that still writes the old name lands in the renamed status.
        $this->place('f3', 'devis');
        $this->assertSame('Proposition', $this->stageOf('f3'));
    }

    public function testARemovedStatusHandsItsFoldersAndNamesToItsTarget(): void
    {
        $this->place('f1', 'Perdu');
        $this->place('f2', 'Refusé');
        $this->place('f3', 'Devis');
        [$devis, $perdu, $refuse] = $this->statuses->all(self::WS);
        $perdu['aliases'] = [];

        $after = $this->statuses->replace(self::WS, [$devis, $perdu], [$refuse['id'] => $perdu['id']]);
        $this->assertSame(['Refusé'], $after[1]['aliases']);
        $this->assertSame('Perdu', $this->stageOf('f2'));
        $this->place('f4', 'refuse');
        $this->assertSame('Perdu', $this->stageOf('f4'));

        // Removed with no target: its folders have no status any more.
        $this->statuses->replace(self::WS, [$after[1]], [$devis['id'] => null]);
        $this->assertSame('', $this->stageOf('f3'));
    }

    public function testAListThatCannotBeKeptIsRefused(): void
    {
        $this->place('f1', 'Devis');
        $list = $this->statuses->all(self::WS);
        foreach ([
            [['name' => 'A', 'color' => 'gray', 'group' => 'open'], ['name' => 'a', 'color' => 'gray', 'group' => 'open']],
            [['name' => ' ', 'color' => 'gray', 'group' => 'open']],
            [['name' => 'A', 'color' => 'pink', 'group' => 'open']],
            [['name' => 'A', 'color' => 'gray', 'group' => 'maybe']],
            array_fill(0, 41, ['name' => 'A', 'color' => 'gray', 'group' => 'open']),
        ] as $bad) {
            try {
                $this->statuses->replace(self::WS, $bad);
                $this->fail('Kept: ' . json_encode($bad));
            } catch (ValidationException) {
            }
        }
        $this->expectException(ValidationException::class);
        $this->statuses->replace(self::WS, [], [$list[0]['id'] => 'nowhere']);
    }

    private function place(string $folder, string $stage): void
    {
        $this->stages->place(self::WS, self::ME, $folder, ['stage' => $stage, 'process' => '', 'at' => time()]);
    }

    private function record(string $folder): array
    {
        return $this->store->byKey(FolderStages::KIND, self::WS, 'folder-stage:' . $folder)['payload'];
    }

    private function stageOf(string $folder): string
    {
        return $this->record($folder)['stage'];
    }
}
