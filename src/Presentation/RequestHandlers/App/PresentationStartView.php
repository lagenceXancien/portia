<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/** « Créer → Présentation » (Yves, 22/11): what the presentation is for, before the AI writes it. */
#[Route(path: '/presentations/new', method: RequestMethod::GET)]
class PresentationStartView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(private WorkFolderRepositoryInterface $folders)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $folder = $this->folders->ofId(new Id((string) ($request->getQueryParams()['folder'] ?? '')));
        } catch (Throwable) {
            return new RedirectResponse('/app/work-folders');
        }
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);

        return new ViewResponse('/templates/app/presentation-start.twig', [
            'folder' => ['id' => (string) $folder->getId(), 'name' => $folder->getName()],
            'active_menu' => '/app/work-folders',
        ]);
    }
}
