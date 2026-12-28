<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\ProcessSheetCheck;
use AgentWork\Infrastructure\Chat\ProcessSheetTool;
use Ai\Domain\Entities\ConversationEntity;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Missions\ProcessSheetRequestHandler;
use Presentation\RequestHandlers\Api\Processes\SaveProcessRequestHandler;
use Presentation\RequestHandlers\Api\Processes\SimulateProcessRequestHandler;
use Presentation\Services\ActionWording;
use Presentation\Services\DocumentTemplates;
use Presentation\Services\ProcessSimulation;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use Tests\Support\ConnectedFlow;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Plan « 4 correctifs », lot B (28/12): whoever the owner lets make processes makes them from the Chat too, with the
 * Agents open to them; the Agents stay the owner's to make, and a refusal leaves nothing behind.
 */
final class ProcessSheetMakersTest extends TestCase
{
    use ConnectedFlow;

    private const PLAIN = "[Processus : Suivi]\n[Tâche : Appeler ; qui : @lanceur]\n[Fin]";
    private const WITH_AGENT = "[Processus : Relecture]\n[Agent : Relire ; agent : Assistant ; consigne : « Relis. »]\n[Fin]";
    private const NEW_AGENT = ['name' => 'Assistant', 'role' => 'Relecture', 'instructions' => '1. Relis la pièce.'];

    protected function setUp(): void
    {
        $this->boot();
    }

    /** @return array{int,array<string,mixed>} */
    private function ask(UserEntity $person, string $path, array $sheet, ?WorkspaceEntity $workspace = null): array
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getMethod')->willReturn($path === '/offer' ? 'GET' : 'POST');
        $request->method('getParsedBody')->willReturn(['sheet' => $sheet]);
        $request->method('getUri')->willReturn(new Uri('/api/missions/process-sheet' . $path));
        $request->method('getAttribute')->willReturnCallback(fn (string $name) => [
            WorkspaceEntity::class => $workspace ?? $this->workspace, UserEntity::class => $person,
            'missionId' => str_starts_with($path, '/offer/') ? substr($path, 7) : null,
        ][$name] ?? null);
        $wording = (new ReflectionClass(ActionWording::class))->newInstanceWithoutConstructor();
        $response = (new ProcessSheetRequestHandler($this->sheets, $wording))->handle($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    /** The same process, saved without its sheet: the status, or the reason. */
    private function save(UserEntity $person, string $text, array $more = []): int|string
    {
        $agents = array_map(
            static fn (array $agent): array => ['id' => (string) $agent['id'], 'name' => (string) $agent['name']],
            $this->agents->availableFor($this->workspace, $this->owner),
        );
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn($more + $this->drafts->draw($this->workspace, $text, $agents, 'fr-FR'));
        $request->method('getAttribute')->willReturnCallback(fn (string $name) => [
            WorkspaceEntity::class => $this->workspace, UserEntity::class => $person,
        ][$name] ?? null);
        $check = new ProcessSheetCheck($this->agents, $this->drafts, $this->templates);
        try {
            return (new SaveProcessRequestHandler($this->templates, $this->audience, $check))->handle($request)->getStatusCode();
        } catch (ValidationException $refused) {
            return $refused->getMessage();
        } catch (HttpException) {
            return 403;
        }
    }

    /** The same sheet tried before it is made (lot D2). @return array{int,array<string,mixed>} */
    private function simulate(UserEntity $person, array $sheet, array $more = []): array
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(['sheet' => $sheet] + $more);
        $request->method('getAttribute')->willReturnCallback(fn (string $name) => [
            WorkspaceEntity::class => $this->workspace, UserEntity::class => $person,
        ][$name] ?? null);
        $simulation = new ProcessSimulation($this->agents, $this->actions, new DocumentTemplates(), $this->templates);
        try {
            $response = (new SimulateProcessRequestHandler($this->sheets, $simulation))->handle($request);
        } catch (ValidationException $refused) {
            // As ExceptionMiddleware answers it.
            return [400, ['message' => $refused->getMessage()]];
        } catch (HttpException) {
            return [403, []];
        }

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    /** @return list<int> how many Agents, processes and dates to start on there are */
    private function made(): array
    {
        $where = (string) $this->workspace->getId();

        return [
            count($this->agents->ownedBy($this->owner, $this->workspace)), count($this->templates->all($where)),
            count(array_filter($this->store->list('process_schedule', $where), static fn (array $row): bool => $row['status'] === 'pending')),
        ];
    }

    public function testAMemberAllowedMakesTheSameProcessByBothWays(): void
    {
        $aissa = $this->member('Aissa');
        $agent = $this->agent('Assistant');
        self::assertSame([403, 403], [$this->ask($aissa, '', ['text' => self::PLAIN])[0], $this->save($aissa, self::PLAIN)]);

        $this->allow([$aissa], [$agent => [$aissa]]);

        [$status, $answer] = $this->ask($aissa, '', ['text' => self::PLAIN]);
        self::assertSame([200, 'Suivi'], [$status, $answer['made']['process']['name'] ?? $answer]);
        self::assertSame(200, $this->save($aissa, self::PLAIN));
        [$status, $answer] = $this->ask($aissa, '', ['text' => self::WITH_AGENT]);
        self::assertSame(200, $status, (string) json_encode($answer));
        $nodes = $this->templates->get($answer['made']['process']['id'], (string) $this->workspace->getId())['payload']['nodes'];
        self::assertSame($agent, $nodes[1]['config']['agent_id']);
        self::assertSame(200, $this->save($aissa, self::WITH_AGENT));
    }

    /** Lot D2: whoever may make the sheet may try it first, under the same rights, and nothing of it is made. */
    public function testASheetIsTriedByWhoeverMayMakeItAndMakesNothing(): void
    {
        $aissa = $this->member('Aissa');
        $agent = $this->agent('Assistant');
        $weekly = str_replace('Relecture]', 'Relecture ; démarre : chaque semaine à partir du 01/12/2026, sur RH / Paie]', self::WITH_AGENT);
        self::assertSame(403, $this->simulate($aissa, ['text' => $weekly])[0]);

        // Allowed to make processes, but not given this Agent.
        $this->allow([$aissa]);
        [$status, $answer] = $this->simulate($aissa, ['text' => $weekly]);
        self::assertSame(422, $status);
        self::assertStringContainsString('Assistant', $answer['message']);

        $this->allow([$aissa], [$agent => [$aissa]]);
        [$status, $answer] = $this->simulate($aissa, ['text' => $weekly]);
        self::assertSame([200, 'done'], [$status, $answer['cases'][0]['state'] ?? $answer]);

        // An Agent that does not exist yet is tried too, without being made.
        $new = ['text' => str_replace('Assistant', 'Relecteur', self::WITH_AGENT), 'new_agents' => [['name' => 'Relecteur'] + self::NEW_AGENT]];
        [$status, $answer] = $this->simulate($this->owner, $new);
        self::assertSame([200, 'done'], [$status, $answer['cases'][0]['state'] ?? $answer]);
        self::assertSame([1, 0, 0], $this->made());
        self::assertSame([[], []], [$this->calls, $this->asked]);
        self::assertSame([], $this->store->list('process_run', (string) $this->workspace->getId()));

        // Taken away since: refused again.
        $this->allow([]);
        self::assertSame(403, $this->simulate($aissa, ['text' => $weekly])[0]);
    }

    /** What the pane sends is read with care: anything else than words is nothing. */
    public function testWhatIsGivenToATrialIsReadWithCare(): void
    {
        $text = "[Processus : Devis ; au lancement, demander : Montant]\n[Tâche #t : Voir {Montant} ; qui : @lanceur]\n[Fin]";
        [$status, $answer] = $this->simulate($this->owner, ['text' => $text], [
            'values' => ['Montant' => ['12', ['x']]], 'ends' => 'oui', 'from' => ['x'],
        ]);

        self::assertSame([200, 'Voir 12'], [$status, $answer['cases'][0]['steps'][0]['label'] ?? $answer]);
        self::assertSame(400, $this->simulate($this->owner, ['text' => 'rien'])[0]);
        // A sentence in no step would be drawn by a model: a trial never asks one.
        [$status, $answer] = $this->simulate($this->owner, ['text' => $text . "\nPuis on prévient le client."]);
        self::assertSame(400, $status);
        self::assertStringContainsString('Puis on prévient le client.', $answer['message']);
        self::assertSame(400, $this->simulate($this->owner, [])[0]);
    }

    public function testAnAgentNotOpenToTheMemberIsRefusedByBothWays(): void
    {
        $aissa = $this->member('Aissa');
        $this->agent('Assistant');
        $this->allow([$aissa]);

        [$status, $answer] = $this->ask($aissa, '', ['text' => self::WITH_AGENT]);
        self::assertSame([422, 'agent_to_choose'], [$status, $answer['code']]);
        self::assertStringContainsString('Assistant', $answer['message']);
        self::assertStringContainsString('available', (string) $this->save($aissa, self::WITH_AGENT));
        self::assertSame([1, 0, 0], $this->made());
    }

    /** A member may change a process that has an Agent of the owner; they may not add one. */
    public function testAProcessKeepsTheAgentItAlreadyHad(): void
    {
        $aissa = $this->member('Aissa');
        $this->agent('Assistant');
        $this->allow([$aissa]);
        self::assertSame(200, $this->save($this->owner, self::WITH_AGENT));
        $process = $this->templates->all((string) $this->workspace->getId())[0];

        self::assertSame(200, $this->save($aissa, self::WITH_AGENT, ['id' => $process['id']]));
    }

    public function testAMemberCannotMakeAnAgentAndNothingIsLeft(): void
    {
        $aissa = $this->member('Aissa');
        $this->allow([$aissa]);
        $this->entities->expects(self::never())->method('persist');
        $sheet = [
            'text' => str_replace('[Processus : Relecture]', '[Processus : Relecture ; démarre : chaque semaine à partir du 01/12/2026, sur RH / Paie]', self::WITH_AGENT),
            'new_agents' => [self::NEW_AGENT], 'savoir_faire' => ['name' => 'Méthode', 'steps' => '1. Lire'],
        ];

        [$status, $answer] = $this->ask($aissa, '', $sheet);

        self::assertSame([403, 'agent_owner_required'], [$status, $answer['code']]);
        self::assertStringContainsString('ask the owner', $answer['message']);
        self::assertSame([0, 0, 0], $this->made());
        // Told before trying, and to the model that writes the sheet.
        [, $checked] = $this->ask($aissa, '/check', $sheet);
        self::assertFalse($checked['may_make_agents']);
        self::assertStringContainsString('ask the owner', $checked['problems'][0]);
        $tool = new ProcessSheetTool($this->sheets, $this->actions);
        $conversation = (new ReflectionClass(ConversationEntity::class))->newInstanceWithoutConstructor();
        self::assertStringContainsString('cannot make an Agent', $tool->call($conversation, $this->workspace, $aissa)->content);
        self::assertStringNotContainsString('cannot make an Agent', $tool->call($conversation, $this->workspace, $this->owner)->content);
    }

    /** Lot A1: a name no step gives is told to the chat as it writes the sheet, before the person sees it. */
    public function testTheChatIsToldOfANameNobodyGives(): void
    {
        $this->agent('Assistant');
        $tool = new ProcessSheetTool($this->sheets, $this->actions);
        $conversation = (new ReflectionClass(ConversationEntity::class))->newInstanceWithoutConstructor();
        $say = fn (string $text): array => json_decode($tool->call(
            $conversation,
            $this->workspace,
            $this->owner,
            null,
            ['sheet' => ['text' => $text]],
        )->content, true);

        self::assertSame('prepared', $say(self::sheetText())['status']);
        $wrong = $say(str_replace('« {Référence} »', '« {Reference du dossier} »', self::sheetText()));
        self::assertSame('incomplete', $wrong['status']);
        self::assertStringContainsString('Reference du dossier', implode(' ', $wrong['sheet']['notes']));
    }

    public function testARightWithdrawnBetweenReadingAndMakingRefuses(): void
    {
        $aissa = $this->member('Aissa');
        $this->allow([$aissa]);
        self::assertSame([], $this->ask($aissa, '/check', ['text' => self::PLAIN])[1]['problems']);
        $this->ask($aissa, '', ['text' => self::PLAIN]);

        $this->allow([]);

        self::assertSame(403, $this->ask($aissa, '', ['text' => str_replace('Suivi', 'Autre', self::PLAIN)])[0]);
        self::assertSame(403, $this->ask($aissa, '/made', ['text' => self::PLAIN])[0], 'nor what they made before');
        self::assertSame([200, ['offer' => null]], $this->ask($aissa, '/offer', []));
        self::assertSame([0, 1, 0], $this->made());
    }

    public function testTheOwnerMakesTheAgentsWithinThePlanOrNothing(): void
    {
        [$status, $answer] = $this->ask($this->owner, '', ['text' => self::WITH_AGENT, 'new_agents' => [self::NEW_AGENT]]);
        self::assertSame([200, 'Assistant'], [$status, $answer['made']['agents'][0]['name'] ?? $answer]);
        self::assertSame([1, 1, 0], $this->made());

        foreach (['Deux', 'Trois', 'Quatre'] as $name) {
            $this->agent($name);
        }
        [$status, $answer] = $this->ask($this->owner, '', [
            'text' => "[Processus : À deux]\n[Agent : Un ; agent : Cinq ; consigne : « x »]\n[Agent : Deux ; agent : Six ; consigne : « x »]\n[Fin]",
            'new_agents' => [['name' => 'Cinq'] + self::NEW_AGENT, ['name' => 'Six'] + self::NEW_AGENT],
        ]);
        self::assertSame([422, 'agent_cap_reached'], [$status, $answer['code']], 'one place left for two Agents');
        self::assertSame([4, 1, 0], $this->made(), 'not even the first of the two');
    }

    /** A sheet the owner cannot make either: an Agent named nowhere, a field nobody fills, a process that is gone. */
    public function testASheetThatCannotRunLeavesNoAgentBehind(): void
    {
        $agents = ['new_agents' => [self::NEW_AGENT]];
        $other = str_replace("\n[Fin]", "\n[Agent : Envoyer ; agent : Inconnu ; consigne : « x »]\n[Fin]", self::WITH_AGENT);
        self::assertSame('agent_to_choose', $this->ask($this->owner, '', ['text' => $other] + $agents)[1]['code']);
        $field = str_replace('« {Référence} » | resultat', '« {Refference} » | resultat', self::sheetText());
        self::assertSame('value_unknown', $this->ask($this->owner, '', ['text' => $field] + $agents)[1]['code']);
        $gone = ['process_id' => '0198c0de-0000-7000-8000-000000000000', 'text' => self::WITH_AGENT];
        self::assertSame(404, $this->ask($this->owner, '', $gone + $agents)[0]);

        self::assertSame([0, 0, 0], $this->made());
    }

    public function testTheSameSheetSentAgainGivesTheSameProcess(): void
    {
        $text = str_replace('[Processus : Relecture]', '[Processus : Relecture ; démarre : chaque semaine à partir du 01/12/2026, sur RH / Paie]', self::WITH_AGENT);
        $sheet = ['text' => $text, 'new_agents' => [self::NEW_AGENT]];
        $first = $this->ask($this->owner, '', $sheet)[1]['made'];
        // As the pane sends it once the Agent exists, then after a reload.
        self::assertSame($first, $this->ask($this->owner, '', ['process_id' => null] + $sheet)[1]['made']);
        self::assertSame($first, $this->ask($this->owner, '/made', $sheet)[1]['made']);
        self::assertSame([1, 1, 1], $this->made());

        // Another choice for the Agent already made: told, not lost nor doubled.
        $changed = ['new_agents' => [['mcp' => true] + self::NEW_AGENT]] + $sheet;
        self::assertNull($this->ask($this->owner, '/made', $changed)[1]['made']);
        [$status, $answer] = $this->ask($this->owner, '', $changed);
        self::assertSame([409, 'process_sheet_already_made'], [$status, $answer['code']]);
        self::assertSame([1, 1, 1], $this->made());
    }

    public function testTwoPeopleWithTheSameSheetEachMakeTheirOwn(): void
    {
        $aissa = $this->member('Aissa');
        $this->allow([$aissa]);
        $mine = $this->ask($this->owner, '', ['text' => self::PLAIN])[1]['made']['process']['id'];

        self::assertNull($this->ask($aissa, '/made', ['text' => self::PLAIN])[1]['made']);
        $theirs = $this->ask($aissa, '', ['text' => self::PLAIN])[1]['made']['process']['id'];

        self::assertNotSame($mine, $theirs);
        self::assertSame($theirs, $this->ask($aissa, '/made', ['text' => self::PLAIN])[1]['made']['process']['id']);
    }

    /** One text for two processes, and a text put back after another change: each is saved. */
    public function testChangingAProcessIsNeverTakenForARepeat(): void
    {
        $text = static fn (string $task): string => str_replace('Appeler', $task, self::PLAIN);
        $first = $this->ask($this->owner, '', ['text' => $text('Un')])[1]['made']['process']['id'];
        $second = $this->ask($this->owner, '', ['text' => $text('Deux')])[1]['made']['process']['id'];
        $label = fn (string $id): string => $this->templates->get($id, (string) $this->workspace->getId())['payload']['nodes'][1]['label'];

        foreach ([$first, $second] as $target) {
            self::assertSame($target, $this->ask($this->owner, '', ['text' => $text('Trois'), 'process_id' => $target])[1]['made']['process']['id']);
            self::assertSame('Trois', $label($target));
        }
        $row = $this->store->get($first);
        $row['payload']['nodes'][1]['label'] = 'Changé depuis';
        $row['payload']['published_at'] += 5;
        $this->store->save($row);
        $this->ask($this->owner, '', ['text' => $text('Trois'), 'process_id' => $first]);

        self::assertSame('Trois', $label($first));
        self::assertSame([0, 2, 0], $this->made());
    }

    /** Kept before the 28/12 by the text alone: found again by who made it, never by someone else. */
    public function testAnOldRecordIsReadByItsAuthorOnly(): void
    {
        $aissa = $this->member('Aissa');
        $this->allow([$aissa]);
        $process = $this->published(self::PLAIN);
        $old = ['process' => ['id' => $process['id'], 'name' => 'Suivi'], 'agents' => [], 'savoir_faire' => null];
        $where = (string) $this->workspace->getId();
        $this->store->create('process_sheet_made', $where, (string) $this->owner->getId(), 'sheet:' . self::PLAIN, $old, null, 'done');

        self::assertSame($old, $this->ask($this->owner, '/made', ['text' => self::PLAIN])[1]['made']);
        self::assertNull($this->ask($aissa, '/made', ['text' => self::PLAIN])[1]['made']);
    }

    public function testASheetUnderWayInAnotherTabIsNotMadeTwice(): void
    {
        $sheet = ['text' => self::PLAIN];
        $key = 'sheet:' . $this->owner->getId() . '::' . self::PLAIN;
        $row = $this->store->create('process_sheet_made', (string) $this->workspace->getId(), (string) $this->owner->getId(), $key, [
            'fingerprint' => 'x', 'agents' => [], 'savoir_faire' => null, 'turn' => 1,
        ]);
        $lease = $this->store->claim($row['id']);
        self::assertSame(409, $this->ask($this->owner, '', $sheet)[0]);

        // The other one was cut: this one goes on.
        $this->store->release($row['id'], (string) $lease);
        self::assertSame(200, $this->ask($this->owner, '', $sheet)[0]);
        self::assertSame([0, 1, 0], $this->made());
    }

    public function testAPersonalSpaceAndSomeoneElsesWorkStayClosed(): void
    {
        [$alone, $personal] = Fixtures::userAndWorkspace();
        self::assertSame(403, $this->ask($alone, '', ['text' => self::PLAIN], $personal)[0]);

        $aissa = $this->member('Aissa');
        $this->allow([$aissa]);
        $mission = $this->store->create('mission', (string) $this->workspace->getId(), (string) $this->owner->getId(), 'm', [], status: 'succeeded');
        self::assertSame(404, $this->ask($aissa, '/offer/' . $mission['id'], [])[0]);
        self::assertSame(200, $this->ask($this->owner, '/offer/' . $mission['id'], [])[0]);
    }
}
