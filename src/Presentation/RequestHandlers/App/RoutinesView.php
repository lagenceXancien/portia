<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use AgentWork\Infrastructure\RuntimeProfile;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Routines » : ce qui tourne sans la personne, les routines d'Agent. La page
 * s'ouvre quand l'espace peut lancer des Agents. L'ancienne adresse /veille y renvoie.
 */
#[Route(path: '/routines', method: RequestMethod::GET)]
#[Route(path: '/veille', method: RequestMethod::GET)]
final class RoutinesView extends AppView implements RequestHandlerInterface
{
    public function __construct(
        private RuntimeProfile $agents,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (str_ends_with($request->getUri()->getPath(), '/veille')) {
            $query = $request->getUri()->getQuery();
            return new RedirectResponse('/app/routines' . ($query !== '' ? '?' . $query : ''));
        }

        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$this->agents->enabled((string) $workspace->getId())) {
            return new RedirectResponse('/app');
        }

        return new ViewResponse('/templates/app/routines.twig', [
            'agents_enabled' => true,
            'initial_folder_id' => trim((string) ($request->getQueryParams()['folder_id'] ?? '')),
            // Une routine proposée par le chat, à reprendre dans le formulaire.
            'initial_proposal_id' => preg_match('/^[0-9a-f-]{36}$/D', (string) ($request->getQueryParams()['proposal'] ?? '')) ? (string) $request->getQueryParams()['proposal'] : '',
        ]);
    }
}
