<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionService;
use AgentWork\Infrastructure\Anthropic\ManagedAgentsClient;
use AgentWork\Infrastructure\Commands\CollectMissionEventsCommand;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\RuntimeProfile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\AgentBench;

/** The words of the Agents as they write them: every work under way at once (24/12). */
final class LiveTextTest extends TestCase
{
    use AgentBench;

    protected function setUp(): void
    {
        $this->openBench();
    }

    public function testTwoAgentsAtWorkAreFollowedAtTheSameTime(): void
    {
        [$first, $second, $stopped] = [$this->atWork('Un'), $this->atWork('Deux'), $this->atWork('Trois')];
        $stopped['payload']['cancel_requested'] = true;
        $this->store->save($stopped);
        $asked = [];

        $this->collect(static function (string $method, string $url) use (&$asked): MockResponse {
            $asked[] = $url;
            preg_match('#/sessions/([^/]+)/#', $url, $session);

            // Three pieces of one sentence, and what the page has no use for.
            return new MockResponse([
                self::said('event_start', $session[1], null),
                self::said('event_delta', $session[1], 'Je lis '),
                self::said('event_delta', $session[1], 'les '),
                self::said('event_delta', $session[1], 'ventes.'),
            ], ['response_headers' => ['content-type' => 'text/event-stream']]);
        });

        self::assertCount(3, $asked);
        self::assertStringContainsString('event_deltas[]=agent.message', urldecode($asked[0]));
        self::assertSame(['Je lis les ventes.'], $this->heardFrom($first), 'one row for the pieces that came together');
        self::assertSame(['Je lis les ventes.'], $this->heardFrom($second));
        self::assertSame([], $this->heardFrom($stopped), 'a work that is being stopped says nothing more');
        self::assertSame([null, null], [$this->cut($first), $this->cut($second)]);
        self::assertNotNull($this->cut($stopped));
    }

    /** The engine looked every five seconds: each action an Agent asked for waited that long (24/12). */
    public function testAnAgentThatStopsIsTakenUpAtOnce(): void
    {
        $this->atWork('Un');
        $woken = $this->launcher->woken;
        $stops = static fn (string $why, array $ids = []): string => 'data: ' . json_encode(['type' => 'session.status_idle',
            'stop_reason' => ['type' => $why] + ($ids === [] ? [] : ['event_ids' => $ids])]) . "\n\n";

        // It asks for two actions, says what it still waits for once the first is answered, then is done.
        $this->collect(static fn (): MockResponse => new MockResponse([$stops('requires_action', ['a', 'b']),
            $stops('requires_action', ['b']), $stops('end_turn')]));

        self::assertSame($woken + 2, $this->launcher->woken);
    }

    public function testAStreamThatIsRefusedDoesNotStopTheOthers(): void
    {
        [$first, $second] = [$this->atWork('Un'), $this->atWork('Deux')];

        $this->collect(static fn (string $method, string $url): MockResponse => str_contains($url, $first['payload']['session_id'])
            ? new MockResponse('{"error":{}}', ['http_code' => 500])
            : new MockResponse([self::said('event_delta', 's', 'Bonjour.')]));

        self::assertSame([[], ['Bonjour.']], [$this->heardFrom($first), $this->heardFrom($second)]);
        self::assertNotNull($this->cut($first), 'the page says that the live text was cut');
        self::assertNull($this->cut($second));
    }

    public function testACutIsSaidOnlyWhileThePageCatchesUp(): void
    {
        $cut = [['payload' => ['last_seen_at' => time()]], ['payload' => ['gap_at' => time() - 5]]];
        self::assertTrue(MissionService::catchingUp(['payload' => []], $cut));
        self::assertFalse(MissionService::catchingUp(['payload' => []], [['payload' => ['gap_at' => time() - 60]]]));
        foreach (['finished_at' => time(), 'cancel_requested' => true] as $key => $value) {
            self::assertFalse(MissionService::catchingUp(['payload' => [$key => $value]], $cut), $key);
        }
    }

    private function atWork(string $what): array
    {
        $this->conversation = $this->newConversation();

        return $this->pass($this->give($what));
    }

    /** What a provider sends for one piece of a message. */
    private static function said(string $type, string $event, ?string $text): string
    {
        return 'data: ' . json_encode(['type' => $type, 'event_id' => 'sevt_' . $event]
            + ($text === null ? [] : ['delta' => ['index' => 0, 'content' => ['type' => 'text', 'text' => $text]]])) . "\n\n";
    }

    private function collect(callable $answers): void
    {
        $http = new MockHttpClient($answers);
        $profile = new RuntimeProfile(['enabled' => true, 'workspace_ids' => [(string) $this->workspace->getId()]]);
        (new CollectMissionEventsCommand($this->store, new AgentsClient($http, 'test'), $this->access, $profile, $http,
            new ManagedAgentsClient($http, 'test'), $this->launcher))->run(new ArrayInput(['--once' => true]), new NullOutput());
    }

    /** @return list<string> */
    private function heardFrom(array $mission): array
    {
        $live = array_filter($this->store->events($mission['id']), static fn (array $event): bool => $event['type'] === 'mission.live');

        return array_values(array_map(static fn (array $event): string => $event['payload']['delta'], $live));
    }

    private function cut(array $mission): ?int
    {
        return $this->store->list('stream', $mission['workspace_id'], $mission['id'])[0]['payload']['gap_at'] ?? null;
    }
}
