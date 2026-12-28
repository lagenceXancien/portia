<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use AgentWork\Application\AgentConnectors;
use AgentWork\Application\ConnectionGrants;
use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionBillingInterface;
use AgentWork\Application\MissionConfigurations;
use AgentWork\Application\MissionContext;
use AgentWork\Application\MissionMembership;
use AgentWork\Application\MissionService;
use AgentWork\Domain\MissionException;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Mcp\Domain\ValueObjects\Permission;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Tests\Support\ConnectedFlow;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Plan « 4 correctifs », lot C (28/12): the applications of a new Agent are chosen on the sheet and kept; for each step,
 * the pane says who acts, with which application and in which state, read again when the process runs.
 */
final class ProcessSheetAppsTest extends TestCase
{
    use ConnectedFlow;

    private const TWO = "[Processus : À deux]\n[Agent : Lire ; agent : Lecteur ; consigne : « Lis. »]\n"
        . "[Agent : Écrire ; agent : Rédacteur ; consigne : « Écris. »]\n[Fin]";
    private const ACTS = "[Processus : Agir]\n[Action : Lire ; outil : registre / REGISTRE_GET_PIECE ; avec : dossier = « A »]\n[Fin]";

    protected function setUp(): void
    {
        $this->boot();
    }

    /** @return list<array<string,mixed>> */
    private static function twoAgents(): array
    {
        $sheet = ['role' => 'Relecture', 'instructions' => '1. Travaille.'];

        return [
            ['name' => 'Lecteur', 'connectors' => ['registre'], 'connector_actions' => ['registre' => ['registre_get_piece']]] + $sheet,
            ['name' => 'Rédacteur', 'connectors' => ['agenda', 'Agenda'], 'mcp' => true] + $sheet,
        ];
    }

    /** An Agent as its works receive it. */
    private function definition(string $agentId): array
    {
        return $this->agents->resolveForMission($agentId, $this->workspace, $this->owner)['definition'];
    }

    public function testEachNewAgentKeepsItsOwnApplications(): void
    {
        $made = $this->sheets->create($this->owner, $this->workspace, ['text' => self::TWO, 'new_agents' => self::twoAgents()]);

        $kept = [];
        foreach ($made['agents'] as $agent) {
            $definition = $this->definition($agent['id']);
            $kept[$agent['name']] = [$definition['connectors'], $definition['connector_actions'], $definition['mcp']];
        }
        self::assertEquals([
            'Lecteur' => [['registre'], ['registre' => ['REGISTRE_GET_PIECE']], ['accepts' => false]],
            'Rédacteur' => [['agenda'], [], ['accepts' => true]],
        ], $kept);
        // What its work is really given: the action chosen at hand, the others by search.
        $given = $this->agentApps->forRun($this->workspace, $this->owner, ['registre'], ['registre'], only: $kept['Lecteur'][1], askWrites: true);
        self::assertSame(
            ['composio__registre_get_piece', AgentConnectors::FIND, AgentConnectors::READ, AgentConnectors::ACT],
            array_keys($given['tools']),
        );
    }

    public function testWithoutAChoiceAnAgentHasNoApplication(): void
    {
        $plain = array_map(static fn (array $agent): array => array_diff_key($agent, ['connectors' => 1, 'mcp' => 1]), self::twoAgents());
        $made = $this->sheets->create($this->owner, $this->workspace, ['text' => self::TWO, 'new_agents' => $plain]);

        $definition = $this->definition($made['agents'][0]['id']);
        self::assertSame([], $definition['connectors']);
        self::assertSame([], (array) $definition['connector_actions']);
        self::assertFalse($definition['mcp']['accepts'] ?? false);
    }

    public function testAnApplicationClosedHereStopsTheSheetBeforeAnyAgentIsMade(): void
    {
        $agents = self::twoAgents();
        $agents[1]['connectors'] = ['ferme'];
        try {
            $this->sheets->create($this->owner, $this->workspace, ['text' => self::TWO, 'new_agents' => $agents]);
            self::fail('made');
        } catch (MissionException $refused) {
            self::assertSame('agent_app_unavailable', $refused->reason);
            self::assertStringContainsString('ferme', (string) $refused->detail);
        }
        self::assertSame([], $this->agents->ownedBy($this->owner, $this->workspace));
    }

    public function testThePaneSaysWhoActsAndInWhichState(): void
    {
        $this->agent('Assistant', ['connectors' => ['registre', 'agenda'], 'mcp' => ['accepts' => true]]);
        $this->connectMcp();
        $text = self::ACTS . "\n[Agent : Relire ; agent : Assistant ; consigne : « Relis. »]";

        $seen = $this->sheets->checked($this->workspace, $this->owner, ['text' => $text]);

        self::assertSame(['by' => 'process', 'state' => 'connected', 'writes' => false, 'asks' => false], $seen['steps'][0]);
        $agent = $seen['steps'][array_key_last($seen['steps'])]['agent'];
        self::assertSame(['registre' => 'connected', 'agenda' => 'to_connect'], array_column($agent['apps'], 'state', 'toolkit'));
        self::assertSame([['name' => 'registre-mcp', 'state' => 'connected']], $agent['servers']);
        self::assertSame([], $seen['problems'], 'an application to connect does not stop the sheet');
        // No secret nor account goes out with the sheet.
        self::assertStringNotContainsString('compte_fictif', (string) json_encode($seen));
    }

    public function testAnActionSaysWhyItCannotRun(): void
    {
        $state = fn (string $text): array => $this->sheets->checked($this->workspace, $this->owner, ['text' => $text])['steps'][0];
        self::assertSame('to_connect', $state(str_replace('registre /', 'crm /', self::ACTS))['state']);
        self::assertSame('unknown', $state(str_replace('GET_PIECE', 'FLY', self::ACTS))['state']);

        $this->connection->setPermission('REGISTRE_GET_PIECE', ComposioConnectionEntity::NEVER, true);
        self::assertSame('refused', $state(self::ACTS)['state']);
        $this->connection->setPermission('REGISTRE_GET_PIECE', ComposioConnectionEntity::ALWAYS, true);

        $writes = str_replace(['GET_PIECE', 'dossier = « A »'], ['CREATE_DRAFT', 'reference = « A » | resultat = « B »'], self::ACTS);
        self::assertTrue($state($writes)['writes']);
        $this->subscribe(['composio' => true]);
        self::assertSame(['plan', 'connected'], [$state($writes)['state'], $state(self::ACTS)['state']], 'a plan that only reads');
        $this->subscribe([]);
        self::assertSame('plan', $state(self::ACTS)['state']);

        $this->subscribe(self::PLAN);
        $this->connection->revoke();
        self::assertSame('expired', $state(self::ACTS)['state']);
    }

    public function testAnMcpActionSaysWhyItCannotRun(): void
    {
        $connection = $this->connectMcp();
        $text = str_replace('registre /', 'registre-mcp /', self::ACTS);
        $state = fn (): string => $this->sheets->checked($this->workspace, $this->owner, ['text' => $text])['steps'][0]['state'];
        self::assertSame('connected', $state());

        $this->connectors->permission($connection, 'REGISTRE_GET_PIECE', Permission::NEVER);
        self::assertSame('refused', $state());
        $connection->markNeedsAuth();
        self::assertSame('expired', $state());
        $connection->markReady();
        $this->subscribe(['composio' => true, 'composio_write' => true]);
        self::assertSame('plan', $state());
    }

    /** The states are those of whoever reads the sheet, never the owner's accounts in their place. */
    public function testEachPersonSeesTheirOwnConnections(): void
    {
        $aissa = $this->member('Aissa');
        $this->allow([$aissa], [$this->agent('Assistant', ['connectors' => ['registre']]) => [$aissa]]);
        $text = self::ACTS . "\n[Agent : Relire ; agent : Assistant ; consigne : « Relis. »]";
        $states = function (UserEntity $person) use ($text): array {
            $steps = $this->sheets->checked($this->workspace, $person, ['text' => $text])['steps'];

            return [$steps[0]['state'], $steps[array_key_last($steps)]['agent']['apps'][0]['state']];
        };

        self::assertSame(['connected', 'connected'], $states($this->owner));
        self::assertSame(['to_connect', 'to_connect'], $states($aissa));
        $theirs = new ComposioConnectionEntity($this->workspace, $aissa, 'registre');
        $theirs->activate('compte_aissa');
        $this->others[] = $theirs;
        self::assertSame(['connected', 'connected'], $states($aissa));
    }

    /** At launch (lot C2): the Agent works without what its person has not connected, and both are told. */
    public function testAStepGoesOnWithoutAnApplicationNotConnectedAndSaysSo(): void
    {
        $agent = $this->agent('Assistant', ['connectors' => ['registre', 'agenda']]);
        $models = $this->createMock(WorkspaceModelAccessService::class);
        $models->method('isAccessible')->willReturn(true);
        $this->entities->method('find')->willReturnCallback(fn (string $class): object => match ($class) {
            UserEntity::class => $this->owner,
            WorkspaceEntity::class => $this->workspace,
            ComposioConnectionEntity::class => $this->connection,
        });
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $members = new MissionMembership($this->entities, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess(
            $this->entities,
            new AccessDecisionService($grants, new AccessResourceDescriptorFactory()),
            $members,
            new ConnectionGrants($this->store, $this->entities, $members),
        );
        $missions = new MissionService(
            $this->store,
            $access,
            $this->runtime,
            $this->createMock(MissionBillingInterface::class),
            $models,
            new MissionConfigurations($this->store, $access, $this->runtime),
            agentDefinitions: $this->agents,
            connectors: $this->agentApps,
        );
        $launch = fn (string $key, string $from): array => $missions->create($this->workspace, $this->owner, [
            'agent_id' => $agent, 'prompt' => 'Relis.', 'sources' => [],
        ], $key, $from)['payload']['configuration'];

        $configuration = $launch('step', 'process');
        self::assertSame(['Agenda'], MissionContext::leftOut($configuration));
        self::assertStringContainsString('« Agenda »', MissionContext::missingConnections($configuration));
        self::assertArrayHasKey('composio__registre_get_piece', $configuration['profile']['tools'] + array_flip($configuration['tools']));
    }
}
