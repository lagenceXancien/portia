<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Ai\Infrastructure\Services\Luma\LumaSweeperHeartbeat;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\SecurityHeadersMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Readiness: can this instance serve traffic right now? 503 tells a load
 * balancer to take it out of the pool. Every component is a boolean.
 */
#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/health/ready', method: RequestMethod::GET)]
final class ReadinessRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private StorageProbe $storage,
        private ConfigurationProbe $configuration,
        private ?LumaSweeperHeartbeat $lumaSweeperHeartbeat = null,
        #[Inject('config.security.provider_remote_assets_enabled')]
        private bool $providerRemoteAssetsEnabled = false,
        #[Inject('config.security.luma_temp_input_sweeper_enabled')]
        private bool $lumaSweeperEnabled = false,
        #[Inject('config.security.luma_temp_input_sweeper_max_staleness')]
        private int $lumaSweeperMaxStaleness = 7_200,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $checks = $this->checks();
        $ready = !in_array(false, $checks, true);

        return new JsonResponse(
            [
                'status' => $ready ? 'ready' : 'not_ready',
                'checks' => $checks,
            ],
            $ready ? StatusCode::OK : StatusCode::SERVICE_UNAVAILABLE,
            [
                'Cache-Control' => 'no-store',
                ...($ready ? [] : ['Retry-After' => '10']),
            ]
        );
    }

    /**
     * One boolean per component, shared with the /health summary.
     *
     * @return array<string, bool>
     */
    public function checks(): array
    {
        $checks = [
            'database' => $this->databaseIsReady(),
            'configuration' => $this->configuration->isConfigured(),
            ...$this->storage->checks(),
        ];

        if ($this->providerRemoteAssetsEnabled) {
            $checks['luma_input_sweeper'] = $this->lumaSweeperEnabled
                && $this->lumaSweeperHeartbeat !== null
                && $this->lumaSweeperHeartbeat->isFresh(
                    $this->lumaSweeperMaxStaleness
                );
        }

        return $checks;
    }

    private function databaseIsReady(): bool
    {
        try {
            return (string) $this->entityManager
                ->getConnection()
                ->fetchOne('SELECT 1') === '1';
        } catch (Throwable) {
            return false;
        }
    }
}
