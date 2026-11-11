<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\StudioMcp;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\Library\ReadItemRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Services\StudioModels;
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
                'instructions' => 'Creations spend the credits of the account that owns the key. Call list_models first: it gives the models, their settings and their price. A video is made in the background: poll get_creation until its state is no longer pending.',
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
        if (!$failed && $name !== 'get_creation') {
            $this->done($request, 'created');
        }

        return self::text($failed || !is_array($data) ? $data : self::creation($data), $failed);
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

    /** What a client needs of a creation, out of the page's full resource. */
    private static function creation(array $item): array
    {
        return array_filter([
            'id' => $item['id'] ?? null,
            'type' => $item['object'] ?? null,
            'state' => $item['state'] ?? null,
            'progress' => $item['progress'] ?? null,
            'credits' => $item['cost'] ?? null,
            'model' => $item['model'] ?? null,
            'title' => $item['title'] ?? null,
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
