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

#[Middleware(SecurityHeadersMiddleware::class)]
#[Route(path: '/health/ready', method: RequestMethod::GET)]
final class ReadinessRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Inject('config.dirs.private_uploads')]
        private string $privateUploadsPath,
        #[Inject('config.dirs.private_embeddings')]
        private string $privateEmbeddingsPath,
        private ?LumaSweeperHeartbeat $lumaSweeperHeartbeat = null,
        #[Inject('config.security.provider_remote_assets_enabled')]
        private bool $providerRemoteAssetsEnabled = false,
        #[Inject('config.security.luma_temp_input_sweeper_enabled')]
        private bool $lumaSweeperEnabled = false,
        #[Inject('config.security.luma_temp_input_sweeper_max_staleness')]
        private int $lumaSweeperMaxStaleness = 7_200,
        private ?\AgentWork\Application\MissionObservability $missions = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $checks = [
            'database' => $this->databaseIsReady(),
            'doctrine_mapping' => $this->mappingIsReady(),
            'private_uploads' => $this->directoryIsReady(
                $this->privateUploadsPath
            ),
            'private_embeddings' => $this->directoryIsReady(
                $this->privateEmbeddingsPath
            ),
        ];
        if ($this->providerRemoteAssetsEnabled) {
            $checks['luma_input_sweeper'] = $this->lumaSweeperEnabled
                && $this->lumaSweeperHeartbeat !== null
                && $this->lumaSweeperHeartbeat->isFresh(
                    $this->lumaSweeperMaxStaleness
                );
        }
        if ($this->missions !== null) { $checks['mission_dispatcher'] = $this->missions->isFresh(); }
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

    /**
     * 04/10: after a deploy the metadata cache held « id_id », « title_title »…
     * for every embedded column; the site answered « ready » while each page
     * failed. Reading a row through the mapping of three core entities fails on
     * such a cache (an empty table still runs the query).
     */
    private function mappingIsReady(): bool
    {
        try {
            foreach ([\Billing\Domain\Entities\PlanEntity::class, \User\Domain\Entities\UserEntity::class, \Workspace\Domain\Entities\WorkspaceEntity::class] as $class) {
                $this->entityManager->getRepository($class)->createQueryBuilder('e')
                    ->select('e')->setMaxResults(1)->getQuery()->getResult();
            }
            $this->entityManager->clear();
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function directoryIsReady(string $path): bool
    {
        return is_dir($path) && is_writable($path);
    }
}
