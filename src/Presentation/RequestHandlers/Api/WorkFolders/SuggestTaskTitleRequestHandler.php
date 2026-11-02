<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Ai\Application\Services\OptionalTitleGenerator;
use Ai\Application\Services\WorkspaceCreditRecorder;
use Ai\Domain\ValueObjects\Content;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** A short title for a task made from a passage; without one, the page keeps its first words. */
#[Path('/work-folders')]
#[Route(path: '/task-title', method: RequestMethod::POST)]
class SuggestTaskTitleRequestHandler extends Api implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    private const MAX_CHARS = 4000;

    public function __construct(
        private Validator $validator,
        private OptionalTitleGenerator $titles,
        private WorkspaceCreditRecorder $credits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['text' => 'required|string']);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $workspace);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $text = mb_substr((string) ((object) $request->getParsedBody())->text, 0, self::MAX_CHARS);

        $result = $this->titles->generate($workspace, new Content($text), $user->getLanguage());
        if ($result !== null) {
            $this->credits->record($workspace, $result->cost);
        }

        return new JsonResponse(['title' => $result?->title->value]);
    }
}
