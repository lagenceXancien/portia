<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Claude Managed Agents, kept in memory and as strict as its documentation (23/12/2026): sessions that remember, one
 * turn at a time, calls that wait for their answer, budgets, files, collaborators.
 *
 * It does not think: the test plays the Agent (reply, call, save…) and reads what the engine was sent.
 */
final class FakeClaude
{
    /** @var array<string,array<string,mixed>> */
    public array $sessions = [];
    /** @var array<string,array{filename:string,bytes:string,session:?string,downloadable:bool}> */
    public array $files = [];
    /** @var list<array{0:string,1:string,2:array<string,mixed>}> every request that reached it, refused ones included */
    public array $requests = [];
    /** @var array<string,array<string,mixed>> agents, environments, vaults, credentials */
    public array $created = [];
    /** @var list<array{0:string,1:string,2:int|string}> */
    private array $incidents = [];
    /** @var null|array{0:int,1:string} */
    private ?array $cut = null;
    /** @var null|array{0:int,1:\Closure} */
    private ?array $gesture = null;
    /** How many requests go by before a session at rest reads what it was just sent. */
    public int $delay = 0;
    private int $wakes = 0;
    private int $ids = 0;
    private int $tick = 0;
    private int $born;

    public function __construct()
    {
        $this->born = time();
    }

    public function client(): MockHttpClient
    {
        return new MockHttpClient(fn (string $method, string $url, array $options) => $this->answer($method, $url, $options));
    }

    /** The same for several processes, the engine kept in a file: the on-screen checks. */
    public static function sharedClient(string $file): MockHttpClient
    {
        return new MockHttpClient(static fn (string $method, string $url, array $options) => self::shared(
            $file,
            static fn (self $claude) => $claude->answer($method, $url, $options),
        ));
    }

    /** One process at a time reads the engine of that file, uses it and puts it back. */
    public static function shared(string $file, \Closure $use): mixed
    {
        $handle = fopen($file, 'c+b');
        flock($handle, LOCK_EX);
        $kept = stream_get_contents($handle);
        $claude = $kept === '' ? new self() : unserialize($kept, ['allowed_classes' => [self::class]]);
        try {
            return $use($claude);
        } finally {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, serialize($claude));
            fclose($handle);
        }
    }

    /**
     * What happens to the next request whose path holds $path: a status refuses it, « lost » carries it out and loses
     * its answer, « dropped » loses it on the way.
     */
    public function next(string $method, string $path, int|string $incident): void
    {
        $this->incidents[] = [$method, $path, $incident];
    }

    /** The same for the request that comes after $count others: a cut anywhere on the way. */
    public function cut(int $count, string $incident): void
    {
        $this->cut = [count($this->requests) + $count, $incident];
    }

    /** Someone acts in Portia while the engine answers the request that comes after $count others. */
    public function meanwhile(int $count, \Closure $gesture): void
    {
        $this->gesture = [count($this->requests) + $count, $gesture];
    }

    // ---- What the Agent does --------------------------------------------------------------------------------------

    /** The Agent writes, and goes on. */
    public function remark(string $text): string
    {
        return $this->record(['type' => 'agent.message', 'content' => [['type' => 'text', 'text' => $text]]]);
    }

    /** The Agent answers and hands back. */
    public function reply(string $text): void
    {
        $this->remark($text);
        $this->idle('end_turn');
    }

    /**
     * The Agent asks the application to act, once or several times in the turn, and waits for the answers.
     *
     * @param array<string,array<string,mixed>>|list<array{0:string,1:array<string,mixed>}> $calls
     * @return list<string> the ids of the calls
     */
    public function call(array $calls): array
    {
        return $this->wait(array_map(
            static fn (array $call): array => ['type' => 'agent.custom_tool_use', 'name' => $call[0], 'input' => $call[1]],
            $calls,
        ));
    }

    /** A command of its own that needs an approval. */
    public function ask(string $tool, array $input, ?string $server = null): string
    {
        return $this->wait([['type' => $server === null ? 'agent.tool_use' : 'agent.mcp_tool_use', 'name' => $tool,
            'input' => $input, 'evaluated_permission' => 'ask'] + ($server === null ? [] : ['mcp_server_name' => $server])])[0];
    }

    /** A file left where deliverables go: written again, it is listed once, under a new id. */
    public function save(string $name, string $bytes): string
    {
        $session = $this->current()['id'];
        $this->files = array_filter($this->files, static fn (array $file): bool =>
            !$file['downloadable'] || $file['filename'] !== $name || $file['session'] !== $session);
        $path = '/mnt/session/outputs/' . $name;
        $call = $this->record(['type' => 'agent.tool_use', 'name' => 'write', 'input' => ['file_path' => $path],
            'evaluated_permission' => 'allow']);
        $this->record(['type' => 'agent.tool_result', 'tool_use_id' => $call,
            'content' => [['type' => 'text', 'text' => 'File created: ' . $path]]]);
        $id = $this->id('file');
        $this->files[$id] = ['filename' => $name, 'bytes' => $bytes, 'session' => $session, 'downloadable' => true];

        return $id;
    }

    public function spend(int $cents): void
    {
        $session = &$this->session();
        $session['spent'] += $cents;
        if ($session['budget'] !== null && $session['spent'] >= $session['budget']) {
            $this->idle('budget_reached');
        }
    }

    /** How much of the conversation its last request read, in tokens. */
    public function reads(int $tokens): void
    {
        $this->record(['type' => 'span.model_request_end', 'model_usage' => ['input_tokens' => 4,
            'cache_read_input_tokens' => $tokens - 504, 'cache_creation_input_tokens' => 100, 'output_tokens' => 400]]);
    }

    /** Its history became too long, and the engine summed it up. */
    public function sumUp(): void
    {
        $this->record(['type' => 'agent.thread_context_compacted']);
    }

    /** A collaborator that did its part. */
    public function collaborator(string $name): string
    {
        $id = $this->id('sthr');
        $this->session()['threads'][$id] = ['id' => $id, 'parent_thread_id' => 'primary', 'status' => 'idle',
            'archived_at' => null, 'agent' => ['type' => 'agent', 'name' => $name, 'model' => ['id' => 'claude-haiku-5-5']]];

        return $id;
    }

    // ---- What it was told ----------------------------------------------------------------------------------------

    /** @return array<string,mixed> the last session opened */
    public function current(): array
    {
        return $this->session();
    }

    /** @return list<array<string,mixed>> */
    public function sent(string $type, ?string $session = null): array
    {
        $events = $session === null ? $this->current()['events'] : $this->sessions[$session]['events'];

        return array_values(array_filter($events, static fn (array $event): bool => $event['type'] === $type));
    }

    /** @return list<string> the messages of the person and of the application, whole */
    public function heard(?string $session = null): array
    {
        return array_map(
            static fn (array $event): string => implode("\n\n", array_column($event['content'], 'text')),
            $this->sent('user.message', $session),
        );
    }

    /** Whether the cut happened, or the gesture: there were enough requests for it. */
    public function happened(): bool
    {
        return $this->cut === null && $this->gesture === null;
    }

    /** Everything the provider was ever told, to look for what must not be there. */
    public function everything(): array
    {
        return array_column($this->requests, 2);
    }

    /** @return list<array<string,mixed>> the bodies sent to that address */
    public function received(string $method, string $path): array
    {
        return array_values(array_map(
            static fn (array $request): array => $request[2],
            array_filter($this->requests, static fn (array $r): bool => $r[0] === $method && $r[1] === $path),
        ));
    }

    // ---- The engine ----------------------------------------------------------------------------------------------

    private function answer(string $method, string $url, array $options): MockResponse
    {
        $parts = parse_url($url);
        $path = substr($parts['path'], 3);
        $raw = $parts['query'] ?? '';
        if (preg_match('/(?:%5B|\[)\d+(?:%5D|\])=/i', $raw) === 1) {
            return self::refusal(400, 'indexed list in the query');
        }
        parse_str($raw, $query);
        $body = $options['body'] ?? '';
        $uploads = $path === '/files' && $method === 'POST';
        $input = is_string($body) && $body !== '' && !$uploads ? json_decode($body, true, 512, JSON_THROW_ON_ERROR) : [];
        $this->requests[] = [$method, $path, $input];
        if ($this->gesture !== null && count($this->requests) > $this->gesture[0]) {
            [, $gesture] = $this->gesture;
            $this->gesture = null;
            $gesture();
        }
        if ($this->wakes > 0 && --$this->wakes === 0) {
            $this->readNext($this->session());
        }
        $incident = $this->incident($method, $path);
        if (is_int($incident)) {
            return self::refusal($incident, 'incident');
        }
        if ($incident === 'dropped') {
            return new MockResponse('', ['error' => 'connection reset']);
        }
        try {
            $result = $uploads ? $this->upload($body) : $this->carryOut($method, $path, $input, $query);
        } catch (\DomainException $error) {
            return self::refusal($error->getCode(), $error->getMessage());
        }
        if ($incident === 'lost') {
            return new MockResponse('', ['error' => 'connection reset']);
        }

        return is_string($result) ? new MockResponse($result) : self::json($result);
    }

    private function carryOut(string $method, string $path, array $input, array $query): array|string
    {
        $steps = explode('/', trim($path, '/'));
        if ($steps[0] === 'sessions' && isset($steps[1])) {
            if (!isset($this->sessions[$steps[1]])) {
                throw new \DomainException('session not found', 404);
            }

            return match ($method . ' ' . ($steps[2] ?? '')) {
                'GET ' => $this->view($this->sessions[$steps[1]]),
                'POST ' => $this->update($this->sessions[$steps[1]], $input),
                'DELETE ' => $this->delete($steps[1]),
                'GET events' => $this->history($this->sessions[$steps[1]]['events'], $query),
                'POST events' => $this->receive($steps[1], $input['events'] ?? []),
                'GET threads' => isset($steps[3])
                    ? ['data' => []] : ['data' => array_values($this->sessions[$steps[1]]['threads'])],
                'POST threads' => $this->archive($this->sessions[$steps[1]]['threads'][$steps[3]]),
                'GET resources' => ['data' => $this->sessions[$steps[1]]['resources']],
                'POST resources' => $this->mount($this->sessions[$steps[1]], $input),
            };
        }
        if ($steps[0] === 'files' && isset($steps[1])) {
            $file = $this->files[$steps[1]] ?? throw new \DomainException('file not found', 404);
            if ($method === 'DELETE') {
                unset($this->files[$steps[1]]);

                return ['id' => $steps[1]];
            }

            return $file['bytes'];
        }

        return match (true) {
            $steps[0] === 'models' => ['id' => $steps[1]],
            $path === '/files' => ['data' => $this->listing($query['scope_id'] ?? null)],
            $path === '/sessions' && $method === 'GET' => ['data' => array_map($this->view(...), array_values($this->sessions))],
            $path === '/sessions' => $this->open($input),
            $method === 'POST' => $this->created[$path . '#' . $this->id(rtrim(end($steps), 's'))]
                = ['id' => rtrim(end($steps), 's') . '_' . $this->ids, 'version' => 1] + $input,
            default => ['data' => array_values(array_filter(
                $this->created,
                static fn (string $key): bool => str_starts_with($key, $path . '#'),
                ARRAY_FILTER_USE_KEY,
            ))],
        };
    }

    private function open(array $input): array
    {
        foreach (['agent', 'environment_id'] as $required) {
            if (empty($input[$required])) {
                throw new \DomainException($required . ' is required', 400);
            }
        }
        $id = $this->id('sesn');
        $this->sessions[$id] = ['id' => $id, 'status' => 'idle', 'created_at' => gmdate('Y-m-d\TH:i:s\Z', $this->born),
            'metadata' => $input['metadata'] ?? [], 'opened_with' => $input, 'resources' => [], 'threads' => [], 'outcomes' => [],
            'budget' => isset($input['budget']) ? (int) $input['budget']['max_list_cost']['amount'] : null, 'spent' => 0,
            'agent' => $this->created['/agents#' . $input['agent']['id']] ?? [], 'events' => [], 'waiting' => [], 'stop' => null];
        foreach ($input['resources'] ?? [] as $resource) {
            $this->mount($this->sessions[$id], $resource);
        }
        $this->receive($id, $input['initial_events'] ?? []);

        return $this->view($this->sessions[$id]);
    }

    private function update(array &$session, array $input): array
    {
        if (isset($input['agent'])) {
            if ($session['status'] !== 'idle') {
                throw new \DomainException('the session is running', 400);
            }
            $session['agent'] = $input['agent'] + $session['agent'];
        }
        if (isset($input['budget'])) {
            $limit = (int) $input['budget']['max_list_cost']['amount'];
            if ($session['budget'] === null || $limit <= $session['spent']) {
                throw new \DomainException($session['budget'] === null ? 'budget_create_only' : 'budget_not_raised', 400);
            }
            $session['budget'] = $limit;
            if ($session['stop'] === 'budget_reached') {
                $this->run($session);
            }
        }

        return $this->view($session);
    }

    /** All of them, or none. */
    private function receive(string $id, array $events): array
    {
        $session = &$this->sessions[$id];
        foreach ($events as $event) {
            $answered = $event['custom_tool_use_id'] ?? $event['tool_use_id'] ?? null;
            $begins = in_array($event['type'], ['user.message', 'user.define_outcome'], true);
            $refused = match (true) {
                $begins && in_array($session['stop'], ['requires_action', 'budget_reached'], true) => 'the session waits: ' . $session['stop'],
                $begins && $session['budget'] !== null && $session['spent'] >= $session['budget'] => 'the budget is spent',
                $event['type'] === 'user.message' && !self::readable($event['content'] ?? []) => 'empty content',
                $answered !== null && !isset($session['calls'][$answered]) => 'unknown call',
                default => null,
            };
            if ($refused !== null) {
                throw new \DomainException($refused, 400);
            }
        }
        // Each comes back as the history holds it.
        $place = count($session['events']);
        $known = array_column($events, 'type');
        foreach ($events as $event) {
            $this->take($session, $event);
        }

        return ['data' => array_values(array_filter(
            array_slice($session['events'], $place),
            static fn (array $event): bool => in_array($event['type'], $known, true),
        ))];
    }

    private function take(array &$session, array $event): void
    {
        $answered = $event['custom_tool_use_id'] ?? $event['tool_use_id'] ?? null;
        if ($event['type'] === 'user.interrupt') {
            $this->add($session, $event);
            foreach ($session['waiting'] as $call => $_) {
                $this->add($session, ['type' => 'agent.tool_result', 'tool_use_id' => $call, 'is_error' => true,
                    'content' => 'Tool execution was interrupted before completion. Please retry.']);
            }
            $session['waiting'] = [];
            if ($session['status'] === 'running' || $session['stop'] === 'requires_action') {
                $this->stop($session, 'end_turn');
            }

            return;
        }
        if ($answered !== null) {
            // A second answer to the same call has no effect.
            if (isset($session['waiting'][$answered])) {
                $this->add($session, $event);
                unset($session['waiting'][$answered]);
                if ($session['waiting'] === []) {
                    $this->run($session);
                }
            }

            return;
        }
        $this->add($session, $event, false);
        if ($session['status'] === 'running') {
            return;
        }
        $this->listen($session);
    }

    /** At rest, it reads what waits: at once, or after a few requests. */
    private function listen(array &$session): void
    {
        if ($this->delay > 0) {
            $this->wakes = $this->delay;
        } else {
            $this->readNext($session);
        }
    }

    /** The next message in the queue starts its own turn. */
    private function readNext(array &$session): void
    {
        foreach ($session['events'] as &$event) {
            if ($event['processed_at'] === null) {
                $event['processed_at'] = $this->now();
                $this->run($session);

                return;
            }
        }
    }

    private function run(array &$session): void
    {
        $session['status'] = 'running';
        $session['stop'] = null;
        $this->add($session, ['type' => 'session.status_running']);
    }

    private function stop(array &$session, string $reason): void
    {
        $session['status'] = 'idle';
        $session['stop'] = $reason;
        $this->add($session, ['type' => 'session.status_idle', 'stop_reason' => ['type' => $reason]
            + ($reason === 'requires_action' ? ['event_ids' => array_keys($session['waiting'])] : [])]);
        if ($reason === 'end_turn') {
            $this->listen($session);
        }
    }

    private function idle(string $reason): void
    {
        $this->stop($this->session(), $reason);
    }

    /** @return list<string> */
    private function wait(array $calls): array
    {
        $session = &$this->session();
        $ids = [];
        foreach ($calls as $call) {
            $ids[] = $id = $this->add($session, $call);
            $session['waiting'][$id] = $session['calls'][$id] = true;
        }
        $this->stop($session, 'requires_action');

        return $ids;
    }

    private function record(array $event): string
    {
        return $this->add($this->session(), $event);
    }

    private function add(array &$session, array $event, bool $processed = true): string
    {
        $id = $this->id('sevt');
        $session['events'][] = ['id' => $id, 'processed_at' => $processed ? $this->now() : null] + $event;

        return $id;
    }

    private function mount(array &$session, array $resource): array
    {
        if (($resource['type'] ?? '') === 'file') {
            $mounted = '/mnt/session/uploads' . ($resource['mount_path'] ?? '/' . $resource['file_id']);
            if (in_array($mounted, array_column($session['resources'], 'mount_path'), true)) {
                throw new \DomainException('already mounted', 400);
            }
            $file = $this->files[$resource['file_id']] ?? throw new \DomainException('file not found', 400);
            $copy = $this->id('file');
            $this->files[$copy] = ['session' => $session['id'], 'downloadable' => false] + $file;
            $resource = ['file_id' => $copy, 'mount_path' => $mounted] + $resource;
        }

        return $session['resources'][] = ['id' => $this->id('res')] + $resource;
    }

    private function archive(array &$thread): array
    {
        $thread['archived_at'] = $this->now();

        return $thread;
    }

    private function delete(string $id): array
    {
        unset($this->sessions[$id]);

        return ['id' => $id];
    }

    private function history(array $events, array $query): array
    {
        $types = (array) ($query['types'] ?? []);
        $from = $query['created_at']['gte'] ?? null;
        $events = array_values(array_filter($events, static fn (array $event): bool =>
            ($types === [] || in_array($event['type'], $types, true))
            && ($from === null || ($event['processed_at'] !== null && $event['processed_at'] >= $from))));
        if (($query['order'] ?? 'asc') === 'desc') {
            $events = array_reverse($events);
        }

        return ['data' => array_slice($events, 0, (int) ($query['limit'] ?? 1000)), 'next_page' => null];
    }

    private function listing(?string $session): array
    {
        $files = array_filter($this->files, static fn (array $file): bool => $session === null || $file['session'] === $session);

        return array_values(array_map(static fn (string $id, array $file): array => ['id' => $id, 'filename' => $file['filename'],
            'downloadable' => $file['downloadable'], 'size_bytes' => strlen($file['bytes'])], array_keys($files), $files));
    }

    /** @param string|\Closure $body the multipart form, read as the network would */
    private function upload(string|\Closure $body): array
    {
        $form = is_string($body) ? $body : '';
        while ($body instanceof \Closure && ($chunk = $body(16384)) !== '') {
            $form .= $chunk;
        }
        preg_match('/filename="?([^"\r\n;]+)"?.*?\r\n\r\n(.*)\r\n--/s', $form, $match);
        $id = $this->id('file');
        $this->files[$id] = ['filename' => $match[1] ?? '', 'bytes' => $match[2] ?? '', 'session' => null, 'downloadable' => false];

        return ['id' => $id, 'filename' => $this->files[$id]['filename']];
    }

    private function view(array $session): array
    {
        return ['id' => $session['id'], 'status' => $session['status'], 'created_at' => $session['created_at'],
            'metadata' => $session['metadata'], 'outcome_evaluations' => $session['outcomes'],
            'usage' => ['list_cost' => ['amount' => (string) $session['spent'], 'currency' => 'USD']]]
            + ($session['budget'] === null ? [] : ['budget' => ['type' => 'limit',
                'max_list_cost' => ['amount' => (string) $session['budget'], 'currency' => 'USD']]]);
    }

    private function &session(): array
    {
        $id = array_key_last($this->sessions) ?? throw new \LogicException('No session was opened.');

        return $this->sessions[$id];
    }

    private function incident(string $method, string $path): int|string|null
    {
        if ($this->cut !== null && count($this->requests) > $this->cut[0]) {
            [, $incident] = $this->cut;
            $this->cut = null;

            return $incident;
        }
        foreach ($this->incidents as $i => [$verb, $part, $incident]) {
            if ($verb === $method && str_contains($path, $part)) {
                unset($this->incidents[$i]);

                return $incident;
            }
        }

        return null;
    }

    private static function readable(array $content): bool
    {
        return $content !== [] && array_filter($content, static fn (array $block): bool =>
            $block['type'] === 'text' && trim($block['text']) === '') === [];
    }

    private function id(string $kind): string
    {
        return $kind . '_' . ++$this->ids;
    }

    private function now(): string
    {
        return gmdate('Y-m-d\TH:i:s', $this->born) . sprintf('.%06dZ', ++$this->tick);
    }

    private static function json(array $data): MockResponse
    {
        return new MockResponse(json_encode($data, JSON_THROW_ON_ERROR));
    }

    private static function refusal(int $status, string $message): MockResponse
    {
        return new MockResponse(json_encode(['error' => ['type' => 'invalid_request_error', 'message' => 'fake: ' . $message]]),
            ['http_code' => $status]);
    }
}
