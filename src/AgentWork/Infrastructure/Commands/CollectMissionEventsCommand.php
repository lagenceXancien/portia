<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Commands;

use AgentWork\Application\MissionAccess;
use AgentWork\Domain\MissionException;
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\Anthropic\ManagedAgentsClient;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\OpenAi\SseDecoder;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use AgentWork\Infrastructure\Temporal\MissionWorkflowLauncher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Agents' words as they write them, for every work under way at once. Read one work after the other, the text of
 * each froze while the others had their fifteen seconds (24/12). An Agent that stops, for an answer or because it is
 * done, is taken up at once too, not at the engine's next round.
 */
final class CollectMissionEventsCommand extends Command
{
    private const LEASE = 30;
    /** An older stream is opened again: the provider may drop it without a word. */
    private const MAX_AGE = 600;
    /** What is heard within a fraction of a second is written down once, not syllable by syllable. */
    private const PACE = 0.3;
    /** What names a part of a text: its words are put together under it. */
    private const PART = ['type', 'turn_id', 'subagent_id', 'item_id', 'output_index', 'content_index'];

    /** @var array<string,array<string,mixed>> the streams open now, by session */
    private array $open = [];

    public function __construct(
        private MissionStore $store,
        private AgentsClient $client,
        private MissionAccess $access,
        private RuntimeProfile $profile,
        private HttpClientInterface $http,
        private ?ManagedAgentsClient $claude = null,
        private ?MissionWorkflowLauncher $launcher = null,
    ) {
        parent::__construct('app:missions:events');
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $once = (bool) $input->getOption('once');
        $until = microtime(true) + 15;
        do {
            $this->look();
            if ($this->open !== []) {
                $this->listen();
            } elseif (!$once) {
                usleep(500000);
            }
        } while (!$once || ($this->open !== [] && microtime(true) < $until));
        foreach (array_keys($this->open) as $session) {
            $this->close($session, 'last_seen_at');
        }

        return Command::SUCCESS;
    }

    /** Opens a stream for each work that has started, closes those of the works that stopped. */
    private function look(): void
    {
        $works = [];
        foreach (['running', 'waiting_user', 'waiting_approval'] as $status) {
            foreach ($this->store->withStatus('mission', $status, 500) as $mission) {
                $session = $mission['payload']['session_id'] ?? null;
                if ($session !== null && $this->profile->enabled($mission['workspace_id'])) {
                    $works[$session] = $mission;
                }
            }
        }
        foreach ($this->open as $session => $stream) {
            if (!isset($works[$session]) || time() - $stream['since'] > self::MAX_AGE) {
                $this->close($session, 'last_seen_at');
            }
        }
        foreach (array_diff_key($works, $this->open) as $session => $mission) {
            $this->open((string) $session, $mission);
        }
    }

    private function open(string $session, array $mission): void
    {
        $job = $this->store->create(
            'stream',
            $mission['workspace_id'],
            $mission['owner_id'],
            $session,
            [],
            $mission['id'],
            'active',
        );
        $lease = $this->store->claim($job['id'], self::LEASE);
        if (!$lease) {
            return;
        }
        $this->open[$session] = [
            'mission' => $mission['id'],
            'provider' => Provider::mission($mission),
            'job' => $job['id'],
            'lease' => $lease,
            'since' => time(),
            'decoder' => new SseDecoder(),
            'words' => [],
            'said_at' => 0.0,
            'asked' => [],
            'response' => null,
        ];
        try {
            $this->access->audience($mission);
            $client = $this->open[$session]['provider'] === Provider::ANTHROPIC ? $this->claude : $this->client;
            $this->open[$session]['response'] = $client?->stream($session)
                ?? throw new MissionException('provider_stream_unavailable');
        } catch (\Throwable) {
            $this->close($session, 'gap_at');
        }
    }

    /** Half a second of every stream: a session that opens is listened to before its Agent begins to speak. */
    private function listen(): void
    {
        $until = microtime(true) + 0.5;
        $responses = array_values(array_filter(array_column($this->open, 'response')));
        foreach ($this->http->stream($responses, self::PACE) as $response => $chunk) {
            $session = (string) $response->getInfo('user_data');
            if (isset($this->open[$session])) {
                try {
                    $quiet = $chunk->isTimeout();
                    if (!$quiet && $chunk->isFirst() && $response->getStatusCode() !== 200) {
                        throw new MissionException('provider_stream_unavailable');
                    }
                    foreach ($quiet ? [] : $this->open[$session]['decoder']->push($chunk->getContent()) as $event) {
                        $this->hear($session, $event);
                    }
                    $this->say($session, !$quiet && $chunk->isLast());
                } catch (\Throwable) {
                    $this->close($session, 'gap_at');
                }
            }
            if (microtime(true) >= $until) {
                break;
            }
        }
    }

    private function hear(string $session, array $event): void
    {
        $stream = $this->open[$session];
        if ($stream['provider'] === Provider::ANTHROPIC) {
            if (($event['type'] ?? '') === 'session.status_idle') {
                $this->wake($session, $event['stop_reason']['event_ids'] ?? []);
            }
            if (($event['type'] ?? '') !== 'event_delta' || ($event['delta']['content']['type'] ?? '') !== 'text') {
                return;
            }
            $event = ['type' => 'response.output_text.delta', 'item_id' => $event['event_id'],
                'content_index' => $event['delta']['index'], 'delta' => $event['delta']['content']['text']];
        }
        if (($event['type'] ?? '') === 'agent.session.environment.failed') {
            $mission = $this->store->get($stream['mission']);
            $mission['payload']['technical_restart_required'] = true;
            $this->store->save($mission);
        }
        // The other provider streams a command's output and its reasoning too: whatever ends in « .delta » goes by, and
        // the page decides where it shows.
        if (!str_ends_with((string) ($event['type'] ?? ''), '.delta') || !is_string($event['delta'] ?? null)) {
            return;
        }
        $part = array_intersect_key($event, array_flip(self::PART));
        $key = MissionStore::json($part);
        $said = ($stream['words'][$key]['delta'] ?? '') . $event['delta'];
        $this->open[$session]['words'][$key] = $part + ['delta' => mb_substr($said, 0, 30000)];
    }

    /** @param list<string> $asked the actions it waits for; it says them again as each one is answered */
    private function wake(string $session, array $asked): void
    {
        $stream = $this->open[$session];
        $this->open[$session]['asked'] = $asked;
        if ($asked === [] || array_diff($asked, $stream['asked']) !== []) {
            $poll = (int) $this->profile->get('poll_seconds', 5);
            $this->launcher?->wake($this->store, $this->store->get($stream['mission']), $poll);
        }
    }

    /** Writes down what was heard, once it is sure that the work may still be followed. */
    private function say(string $session, bool $last): void
    {
        $stream = $this->open[$session];
        if ($last || microtime(true) - $stream['said_at'] >= self::PACE) {
            $mission = $stream['words'] === [] ? null : $this->store->get($stream['mission']);
            if ($mission !== null) {
                if (
                    $mission['payload']['context_revoked'] || ($mission['payload']['cancel_requested'] ?? false)
                    || $mission['payload']['session_id'] !== $session
                ) {
                    throw new MissionException('provider_stream_unavailable');
                }
                $this->access->audience($mission);
            }
            foreach ($stream['words'] as $part) {
                $this->store->appendEvent($stream['mission'], 'mission.live', $part);
            }
            $this->store->renewLease($stream['job'], $stream['lease'], self::LEASE);
            $this->open[$session] = ['words' => [], 'said_at' => microtime(true)] + $stream;
        }
        if ($last) {
            $this->close($session, 'last_seen_at');
        }
    }

    /** @param 'gap_at'|'last_seen_at' $moment what is kept of it: the page says when a stream was cut */
    private function close(string $session, string $moment): void
    {
        $stream = $this->open[$session];
        unset($this->open[$session]);
        $stream['response']?->cancel();
        try {
            $job = $this->store->get($stream['job']);
            $job['payload'][$moment] = time();
            $this->store->save($job);
            // Cut or ended by itself, it is opened again a few seconds later, not at once.
            $this->store->renewLease($stream['job'], $stream['lease'], 3);
        } catch (\Throwable) {
            // The lease ends by itself.
        }
    }
}
