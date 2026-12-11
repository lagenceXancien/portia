<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Companion;

use Companion\Infrastructure\CompanionStore;
use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;

/**
 * What a linked computer calls with its token: say hello, wait for work, hand back a result, unlink itself.
 *
 * The computer only ever calls out, so nothing on it listens and no tunnel is needed. Since 0.5, when the event
 * server is on, hello tells it where to listen: it reads its actions (`next?wait=0`) each time it is rung there and
 * once each time it connects, and never asks otherwise. Older apps keep the long poll (`next` without `wait`).
 */
#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/api/companion/hello', method: RequestMethod::POST)]
#[Route(path: '/api/companion/actions/next', method: RequestMethod::GET)]
#[Route(path: '/api/companion/actions/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/api/companion/actions/[uuid:id]/result', method: RequestMethod::POST)]
#[Route(path: '/api/companion/device', method: RequestMethod::DELETE)]
final class CompanionDeviceRequestHandler implements RequestHandlerInterface
{
    /** Held under the usual proxy timeouts; the computer asks again straight away. */
    private const WAIT_SECONDS = 25;

    public function __construct(
        private CompanionStore $store,
        #[Inject('config.realtime.enabled')]
        private bool $realtime,
        #[Inject('config.realtime.stream_url')]
        private string $streamUrl,
    ) {
    }

    /** @return list<array{path:string,label:string}> */
    private static function paths(mixed $list): array
    {
        $paths = [];
        foreach (is_array($list) ? array_slice($list, 0, 50) : [] as $item) {
            if (is_array($item) && is_string($item['path'] ?? null) && trim($item['path']) !== '') {
                $paths[] = [
                    'path' => mb_substr(trim($item['path']), 0, 500),
                    'label' => mb_substr(trim(is_string($item['label'] ?? null) ? $item['label'] : basename($item['path'])), 0, 80),
                ];
            }
        }

        return $paths;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $token = preg_match('/\ABearer[ \t]+(\S+)\z/Di', $request->getHeaderLine('Authorization'), $match) === 1 ? $match[1] : '';
        $device = $this->store->deviceByToken($token);
        if ($device === null) {
            return new JsonResponse(['message' => 'This computer is no longer linked.'], StatusCode::UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }

        $path = $request->getUri()->getPath();
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];

        if ($request->getMethod() === 'DELETE') {
            $this->store->forget($device['id']);

            return new EmptyResponse();
        }

        if (str_ends_with($path, '/hello')) {
            return $this->hello($device, $body);
        }

        // A write's approval given from the Chat; the computer asks while its card is open.
        if ($request->getMethod() === 'GET' && !str_ends_with($path, '/next')) {
            return new JsonResponse(
                ['decision' => $this->store->decisionFor($device, (string) $request->getAttribute('id'))],
                StatusCode::OK,
                ['Cache-Control' => 'no-store']
            );
        }

        if (str_ends_with($path, '/next')) {
            return $this->next($device, $token, self::waitSeconds($request->getQueryParams()));
        }

        $done = $this->store->finish(
            $device,
            (string) $request->getAttribute('id'),
            is_string($body['status'] ?? null) ? $body['status'] : '',
            is_array($body['output'] ?? null) ? $body['output'] : null,
            is_string($body['error'] ?? null) ? mb_substr($body['error'], 0, 2000) : null,
        );

        return $done
            ? new JsonResponse(['ok' => true], StatusCode::OK, ['Cache-Control' => 'no-store'])
            : new JsonResponse(['message' => 'This action is not waiting for a result.'], StatusCode::CONFLICT, ['Cache-Control' => 'no-store']);
    }

    /**
     * How long `next` may hold the computer. A computer that listens on the event server asks with exactly `wait=0`
     * and is answered at once: it was rung, or it just connected. Anything else is the long poll of the older apps.
     */
    public static function waitSeconds(array $query): int
    {
        return ($query['wait'] ?? null) === '0' ? 0 : self::WAIT_SECONDS;
    }

    private function hello(array $device, array $body): ResponseInterface
    {
        $this->store->hello(
            $device,
            is_string($body['name'] ?? null) ? $body['name'] : '',
            is_string($body['version'] ?? null) ? $body['version'] : '',
            self::paths($body['folders'] ?? null),
            self::paths($body['rules'] ?? null),
            self::paths($body['places'] ?? null),
        );

        $hello = [
            'device' => ['id' => Uuid::fromBytes($device['id'])->toString(), 'name' => (string) $device['name']],
            'account' => ['name' => $this->store->accountName($device['user_id'])],
        ];
        // Where to listen instead of polling. Absent: the event server is off, the computer keeps the long poll.
        if ($this->realtime && $this->streamUrl !== '') {
            $hello['stream'] = ['url' => $this->streamUrl];
        }

        return new JsonResponse($hello, StatusCode::OK, ['Cache-Control' => 'no-store']);
    }

    /** The oldest action waiting for the computer, held up to $wait seconds for one to come; 204 when none came. */
    private function next(array $device, string $token, int $wait): ResponseInterface
    {
        set_time_limit($wait + 15);
        $until = microtime(true) + $wait;
        do {
            $action = $this->store->claimNext($device);
            if ($action !== null) {
                return new JsonResponse([
                    'id' => Uuid::fromBytes($action['id'])->toString(),
                    'kind' => (string) $action['kind'],
                    'params' => json_decode((string) $action['params'], true) ?: (object) [],
                    'asked_at' => (new DateTimeImmutable((string) $action['created_at']))->format(DATE_ATOM),
                    'conversation' => array_filter(
                        ['id' => $action['conversation_id'] ?? null, 'title' => (string) $action['conversation_title']],
                        fn ($value): bool => $value !== null
                    ),
                ], StatusCode::OK, ['Cache-Control' => 'no-store']);
            }
            if ($wait === 0) {
                break;
            }
            usleep(700_000);
        } while (microtime(true) < $until && connection_status() === CONNECTION_NORMAL);
        // Still seen after a long wait: the Chat knows the computer is there.
        $this->store->deviceByToken($token);

        return new EmptyResponse(StatusCode::NO_CONTENT, ['Cache-Control' => 'no-store']);
    }
}
