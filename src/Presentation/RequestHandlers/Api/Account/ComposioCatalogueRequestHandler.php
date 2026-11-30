<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Composio\Application\ComposioConnectionService;
use Composio\Application\ComposioToolkits;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * Composio's public toolkit catalogue for signed-in members when open-all mode
 * is active, filtered through the installation's per-toolkit overrides and
 * annotated with this person's active connections and effective write rights.
 */
#[Route(path: '/composio/catalogue', method: RequestMethod::GET)]
final class ComposioCatalogueRequestHandler extends AccountApi implements RequestHandlerInterface
{
    public function __construct(
        private ComposioConnectionService $composio,
        private ComposioToolkits $toolkits,
        private ComposioToolkitDirectory $directory,
        private ComposioConnectionRepositoryInterface $connections,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $user instanceof UserEntity ? $user->getCurrentWorkspace() : null;

        if (!$user instanceof UserEntity || $workspace === null || !$this->composio->isGrantedFor($workspace)) {
            return new JsonResponse(
                ['code' => 'composio_not_granted'],
                StatusCode::FORBIDDEN,
                ['Cache-Control' => 'private, no-store'],
            );
        }

        if (!$this->toolkits->isOpenAll()) {
            return new JsonResponse(
                ['items' => [], 'next_cursor' => null, 'total' => 0],
                headers: ['Cache-Control' => 'private, no-store'],
            );
        }

        $query = $request->getQueryParams();
        $q = is_string($query['q'] ?? null) ? $query['q'] : '';
        $cursor = is_string($query['cursor'] ?? null) ? $query['cursor'] : null;
        $category = is_string($query['category'] ?? null) ? $query['category'] : null;

        try {
            $page = $this->directory->search($q, $cursor, $category);
        } catch (Throwable) {
            return new JsonResponse(
                ['code' => 'composio_unavailable'],
                StatusCode::BAD_GATEWAY,
                ['Cache-Control' => 'private, no-store'],
            );
        }

        $connected = [];
        foreach ($this->connections->listForUser($workspace->getId(), $user->getId()) as $connection) {
            if ($connection->isUsable()) {
                $connected[$connection->getToolkit()] = true;
            }
        }

        $planWrites = $this->composio->allowsWritingFor($workspace);
        $items = [];
        foreach ($page['items'] as $item) {
            $slug = is_string($item['slug'] ?? null) ? strtolower(trim($item['slug'])) : '';
            if (
                $slug === ''
                || ($item['no_auth'] ?? false) === true
                || !$this->toolkits->isAvailable($slug)
            ) {
                continue;
            }

            $name = is_string($item['name'] ?? null) && trim($item['name']) !== ''
                ? trim($item['name'])
                : $this->toolkits->label($slug);

            $items[] = [
                'slug' => $slug,
                'label' => $this->toolkits->isDescribed($slug) ? $this->toolkits->label($slug) : $name,
                'name' => $name,
                'description' => is_string($item['description'] ?? null) ? $item['description'] : '',
                'logo' => is_string($item['logo'] ?? null) ? $item['logo'] : $this->toolkits->logo($slug),
                'category' => is_string($item['category'] ?? null) ? $item['category'] : null,
                'actions' => is_int($item['actions'] ?? null) ? $item['actions'] : null,
                'connected' => isset($connected[$slug]),
                'writes' => $planWrites && $this->toolkits->allowsWriting($slug),
                'configured' => true,
            ];
        }

        return new JsonResponse(
            [
                'items' => $items,
                'next_cursor' => $page['next_cursor'],
                'total' => $page['total'],
            ],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
