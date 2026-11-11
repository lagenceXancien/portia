<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\StudioMcp;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\Library\ListItemsRequestHandler;
use Presentation\RequestHandlers\Api\Library\ReadItemRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\ServerRequestHandler;
use Presentation\Services\StudioModels;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The Image and Video studios as an MCP server (Streamable HTTP, stateless), so an MCP client such as
 * Claude Code drives them with a personal API key (`X-Api-Key`). Every tool hands over to the handler
 * the studio's own page calls: plan gates, access checks, credits and errors are theirs, not copied here.
 */
#[Path('/mcp/studios')]
#[Route(path: '/', method: RequestMethod::POST)]
#[Route(path: '/', method: RequestMethod::GET)]
class StudioMcpRequestHandler extends Api implements RequestHandlerInterface
{
    private const SETTINGS = ['type' => 'object', 'description' => 'Settings of the model, by key, as list_models gives them (duration, resolution, aspect_ratio...).'];

    public function __construct(
        private StudioModels $models,
        private ImagesApi $images,
        private VideoApi $videos,
        private ReadItemRequestHandler $items,
        private ExceptionMiddleware $errors,
        private EntityManagerInterface $em,
        private ListItemsRequestHandler $library,
        private CanonicalPublicUrl $urls,
        // The whole application, asked for only when read_data runs: it routes to this very handler too.
        private ContainerInterface $container,
        #[Inject('config.dirs.root')]
        private string $rootDir = '',
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // No server-to-client stream: the spec asks for 405 on GET.
        if ($request->getMethod() !== 'POST') {
            return new JsonResponse(null, StatusCode::METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }

        $rpc = $this->payload($request);
        $id = $rpc['id'] ?? null;
        $method = $rpc['method'] ?? null;
        if (($rpc['jsonrpc'] ?? '') !== '2.0' || !is_string($method) || ($id !== null && !is_string($id) && !is_int($id))) {
            return $this->error(null, -32600, 'Invalid request.');
        }
        if ($id === null) {
            return new JsonResponse(null, StatusCode::ACCEPTED); // a notification
        }

        $params = is_array($rpc['params'] ?? null) ? $rpc['params'] : [];
        $result = match ($method) {
            'initialize' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => 'Portia Studios', 'version' => '1.0.0'],
                'instructions' => 'You act in Portia for the account that owns the key, with its rights; creations spend its credits. To create: list_models first (models, settings, price), then create_image or create_video; a video is made in the background, poll get_creation until its state is no longer pending. To start from what exists: list_creations finds images and videos of the library, upload_file adds a local file to it, and their ids go in image_ids. For the rest of Portia (folders, tasks, processes, meetings, agents...): find_data then read_data, read only.',
            ],
            'ping' => (object) [],
            'tools/list' => ['tools' => self::tools()],
            'tools/call' => $this->call($request, (string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []),
            default => null,
        };

        if ($method === 'initialize') {
            $this->done($request, 'connected');
        }

        return $result === null
            ? $this->error($id, -32601, 'Method not found.')
            : new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], headers: ['Cache-Control' => 'no-store']);
    }

    private function call(ServerRequestInterface $request, string $name, array $arguments): ?array
    {
        if ($name === 'list_models') {
            $workspace = $request->getAttribute(WorkspaceEntity::class);
            $type = $arguments['type'] ?? '';
            if (!$workspace instanceof WorkspaceEntity || !in_array($type, ['image', 'video'], true)) {
                return self::text(['message' => 'type must be "image" or "video".'], true);
            }

            $this->done($request, 'listed');

            return self::text(self::models($this->models->services($workspace, $type)));
        }

        if ($name === 'upload_file') {
            $user = $request->getAttribute(UserEntity::class);
            $workspace = $request->getAttribute(WorkspaceEntity::class);
            if (!$user instanceof UserEntity || !$workspace instanceof WorkspaceEntity) {
                return self::text(['message' => 'No workspace to upload to.'], true);
            }
            $url = $this->urls->forPath('/api/mcp/upload/' . UploadTicket::issue((string) $user->getId()->getValue(), (string) $workspace->getId()->getValue()));

            return self::text([
                'command' => 'curl -sS -F "file=@PATH_TO_THE_FILE" "' . $url . '"',
                'how' => 'Run the command in a shell with the path of the local file (image or video). It answers with the id of the library item, to use in image_ids. The address works for ' . (UploadTicket::LIFETIME / 60) . ' minutes and for several files.',
            ]);
        }

        if ($name === 'find_data') {
            return self::text($this->readable((string) ($arguments['query'] ?? '')));
        }

        if ($name === 'read_data') {
            return $this->read($request, (string) ($arguments['path'] ?? ''), is_array($arguments['query'] ?? null) ? $arguments['query'] : []);
        }

        // The body the studio's page would have posted. Named arguments win over `settings`.
        $settings = is_array($arguments['settings'] ?? null) ? $arguments['settings'] : [];
        $body = array_filter(['model' => $arguments['model'] ?? null, 'prompt' => $arguments['prompt'] ?? null], 'is_string') + $settings;
        $ids = array_values(array_filter((array) ($arguments['image_ids'] ?? []), 'is_string'));

        [$handler, $sub] = match ($name) {
            'create_image' => [$this->images, $request->withParsedBody((object) ($body + ($ids === [] ? [] : [
                'source_image_ids' => $ids,
                'source_image_targets' => array_fill(0, count($ids), 'images'),
            ])))],
            'create_video' => [$this->videos, $request->withParsedBody((object) ($body + ($ids === [] ? [] : ['frame_library_item_ids' => $ids])))],
            'get_creation' => [$this->items, $request->withAttribute('id', (string) ($arguments['id'] ?? ''))],
            'list_creations' => [$this->library, $request
                ->withAttribute('type', ($arguments['type'] ?? '') === 'video' ? 'videos' : 'images')
                ->withQueryParams(array_filter([
                    'query' => is_string($arguments['query'] ?? null) ? $arguments['query'] : null,
                    'limit' => min(50, max(1, (int) ($arguments['limit'] ?? 20))),
                    'starting_after' => is_string($arguments['after'] ?? null) ? $arguments['after'] : null,
                    'sort' => 'created_at:desc',
                ]))],
            default => [null, null],
        };
        if ($handler === null) {
            return null;
        }
        if ($name === 'get_creation' && !\Ramsey\Uuid\Uuid::isValid($sub->getAttribute('id'))) {
            return self::text(['message' => 'id must be the id of a creation.'], true);
        }

        // The page's own error answers (credits, plan, validation), as a tool error the model can read.
        $response = $this->errors->process($sub->withUploadedFiles([]), $handler);
        $data = json_decode((string) $response->getBody(), true);
        $failed = $response->getStatusCode() >= 400;
        if ($failed || !is_array($data)) {
            return self::text($data, true);
        }
        if ($name === 'list_creations') {
            return self::text(array_map(self::creation(...), $data['data'] ?? []));
        }
        if ($name !== 'get_creation') {
            $this->done($request, 'created');
        }

        return self::text(self::creation($data));
    }

    /**
     * A step of the « Create from Claude » guide (settings, API keys) really done: the page ticks it.
     * Written once per step; never worth failing a tool call for.
     */
    private function done(ServerRequestInterface $request, string $step): void
    {
        $user = $request->getAttribute(UserEntity::class);
        if (!$user instanceof UserEntity || in_array($step, $user->getPreferences()->studioMcp, true)) {
            return;
        }

        try {
            $user->setPreferences(['studio_mcp' => [...$user->getPreferences()->studioMcp, $step]]);
            $this->em->flush();
        } catch (Throwable) {
        }
    }

    /**
     * What may be read in Portia: the GET addresses of its own API inventory (docs/openapi.json) whose
     * address or name holds every word asked for. An address with {braces} wants an id found by another.
     */
    private function readable(string $query): array
    {
        $words = array_filter(preg_split('/[^a-z0-9]+/', strtolower($query)) ?: []);
        $found = [];
        foreach (json_decode((string) @file_get_contents($this->rootDir . '/docs/openapi.json'), true)['paths'] ?? [] as $path => $operations) {
            $summary = $operations['get']['summary'] ?? null;
            $text = strtolower($path . ' ' . $summary);
            if ($summary === null || str_starts_with($path, '/mcp') || array_filter($words, fn ($word) => !str_contains($text, $word)) !== []) {
                continue;
            }
            $found[] = ['path' => '/api' . $path, 'what' => $summary];
        }

        return array_slice($found, 0, 40);
    }

    /**
     * One GET of Portia's own API, run through the whole application as if the client had asked for it
     * with its key: the route's own access checks answer. Read only, and never the admin API.
     */
    private function read(ServerRequestInterface $request, string $path, array $query): array
    {
        if (preg_match('#^/api/[A-Za-z0-9/_.-]+$#D', $path) !== 1 || str_contains($path, '..') || str_starts_with($path, '/api/mcp')) {
            return self::text(['message' => 'path must be an address under /api/, as find_data gives them.'], true);
        }

        $query = array_filter($query, 'is_scalar');
        try {
            // A request of its own, carrying only who asks: what the middlewares left on this one (its
            // language, its route, its body) belongs to the MCP call, and misled the next route.
            $response = $this->container->get(ServerRequestHandler::class)->handle(new \Laminas\Diactoros\ServerRequest(
                serverParams: $request->getServerParams(),
                uri: $request->getUri()->withPath($path)->withQuery(http_build_query($query)),
                method: 'GET',
                headers: array_filter([
                    'X-Api-Key' => $request->getHeaderLine('X-Api-Key'),
                    'X-Workspace-Id' => $request->getHeaderLine('X-Workspace-Id'),
                    'Accept' => 'application/json',
                ]),
                queryParams: $query,
            ));
        } catch (Throwable) {
            return self::text(['message' => 'Nothing can be read at this address.'], true);
        }

        $body = (string) $response->getBody();
        // A page, a redirect or nothing at all is not data to read.
        if ($body === '' || $response->getStatusCode() >= 300 || !str_contains($response->getHeaderLine('Content-Type'), 'json')) {
            return self::text(['message' => 'Nothing can be read at this address.', 'status' => $response->getStatusCode()], true);
        }
        // ponytail: a long answer is cut, not paged; add a cursor argument if lists outgrow it.
        $cut = strlen($body) > 60000;

        return ['content' => [['type' => 'text', 'text' => $cut ? substr($body, 0, 60000) . "\n[cut: narrow the request with query]" : $body]], 'isError' => false];
    }

    /** What a client needs of a creation, out of the page's full resource. */
    public static function creation(array $item): array
    {
        return array_filter([
            'id' => $item['id'] ?? null,
            'type' => $item['object'] ?? null,
            'state' => $item['state'] ?? null,
            'progress' => $item['progress'] ?? null,
            'credits' => $item['cost'] ?? null,
            'model' => $item['model'] ?? null,
            'title' => $item['title'] ?? null,
            'prompt' => $item['params']['prompt'] ?? null,
            'created_at' => $item['created_at'] ?? null,
            'url' => $item['output_file']['url'] ?? null,
            'urls' => array_column($item['output_files'] ?? [], 'url'),
            'cover_url' => $item['cover_image']['url'] ?? null,
        ], fn ($value) => $value !== null && $value !== []);
    }

    /** The models the plan grants, with the settings they take and what they cost. */
    private static function models(array $services): array
    {
        $models = [];
        foreach ($services as $service) {
            foreach ($service['models'] as $model) {
                if (!$model['granted']) {
                    continue;
                }
                $settings = [];
                foreach ($model['config']['params'] ?? [] as $field) {
                    $settings[$field['key'] ?? ''] = array_map(fn ($option) => is_array($option) ? ($option['value'] ?? null) : $option, $field['options'] ?? []);
                }
                $models[] = array_filter([
                    'model' => $model['key'],
                    'name' => $model['name'] ?? null,
                    'provider' => $service['name'] ?? $service['key'],
                    'description' => $model['description'] ?? null,
                    'credits' => $model['estimation'],
                    'credits_by_settings' => $model['estimations'] ?? null,
                    'settings' => $settings,
                    'input_images' => array_intersect_key($model['config']['frames'] ?? $model['config']['images'] ?? [], ['required' => 1, 'limit' => 1]),
                ], fn ($value) => $value !== null && $value !== []);
            }
        }

        return $models;
    }

    private static function tools(): array
    {
        $creation = fn (string $images) => ['type' => 'object', 'required' => ['model', 'prompt'], 'properties' => [
            'model' => ['type' => 'string', 'description' => 'A model key from list_models.'],
            'prompt' => ['type' => 'string'],
            'settings' => self::SETTINGS,
            'image_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $images],
        ]];

        return [
            ['name' => 'list_models', 'description' => 'The image or video models this account may use, their settings and their price in credits.',
                'annotations' => ['readOnlyHint' => true],
                'inputSchema' => ['type' => 'object', 'required' => ['type'], 'properties' => ['type' => ['type' => 'string', 'enum' => ['image', 'video']]]]],
            ['name' => 'create_image', 'description' => 'Create an image in the Image studio. Spends credits. Returns its id and, once ready, its URL.',
                'inputSchema' => $creation('Ids of library images to use as references.')],
            ['name' => 'create_video', 'description' => 'Create a video in the Video studio. Spends credits. Made in the background: follow it with get_creation.',
                'inputSchema' => $creation('Ids of library images to use as frames, in order (first = start image).')],
            ['name' => 'list_creations', 'description' => 'The images or videos of the library, newest first, optionally searched by words. Gives their ids, to reuse in image_ids.',
                'annotations' => ['readOnlyHint' => true],
                'inputSchema' => ['type' => 'object', 'required' => ['type'], 'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['image', 'video']],
                    'query' => ['type' => 'string', 'description' => 'Words to search for.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'after' => ['type' => 'string', 'description' => 'Id of the last item of the previous page.'],
                ]]],
            ['name' => 'upload_file', 'description' => 'Add a local image or video to the library, to use it as a reference. Gives a shell command to run with the path of the file; the command answers with the id of the library item.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []]],
            ['name' => 'find_data', 'description' => 'What can be read in the rest of Portia (folders, tasks, processes, meetings, agents, routines...): the addresses matching the words given, for read_data.',
                'annotations' => ['readOnlyHint' => true],
                'inputSchema' => ['type' => 'object', 'required' => ['query'], 'properties' => ['query' => ['type' => 'string', 'description' => 'One or two English words, e.g. "folders", "tasks", "processes".']]]],
            ['name' => 'read_data', 'description' => 'Read one address given by find_data, with the rights of the account. Read only.',
                'annotations' => ['readOnlyHint' => true],
                'inputSchema' => ['type' => 'object', 'required' => ['path'], 'properties' => [
                    'path' => ['type' => 'string', 'description' => 'An address under /api/, its {braces} replaced by real ids.'],
                    'query' => ['type' => 'object', 'description' => 'Query parameters (limit, query, sort...).'],
                ]]],
            ['name' => 'get_creation', 'description' => 'The state of an image or a video and, once ready, its URL.',
                'annotations' => ['readOnlyHint' => true],
                'inputSchema' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]]],
        ];
    }

    private static function text(mixed $data, bool $isError = false): array
    {
        return ['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]], 'isError' => $isError];
    }

    private function error(string|int|null $id, int $code, string $message): ResponseInterface
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], StatusCode::BAD_REQUEST);
    }
}
