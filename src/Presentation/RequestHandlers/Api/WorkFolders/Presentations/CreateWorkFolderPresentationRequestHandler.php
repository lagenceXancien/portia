<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Presentations;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;
use Presentation\RequestHandlers\Api\WorkFolders\WorkFoldersApi;
use Presentation\Resources\Api\ClientPresentationResource;
use Presentation\Response\JsonResponse;
use Presentation\Services\PresentationDraft;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Créer → Présentation » in a project (Yves, 22/11): whoever may work in the project picks what it is for, the AI
 * writes a first draft from the project, and the presentation shows in the project among its creations.
 */
#[Route(path: '/[uuid:folder_id]/presentations', method: RequestMethod::POST)]
class CreateWorkFolderPresentationRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ClientPresentationRepositoryInterface $presentations,
        private \WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface $links,
        private PresentationDraft $draft,
        private Validator $validator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'goal' => 'required|string|in:update,showcase,proposal,blank',
        ]);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $goal = (string) ((object) $request->getParsedBody())->goal;

        $title = mb_substr(match ($goal) {
            'update' => __('Where we stand · :name', [':name' => $folder->getName()]),
            'showcase' => __('Our creations · :name', [':name' => $folder->getName()]),
            'proposal' => __('Our proposal · :name', [':name' => $folder->getName()]),
            default => __('Presentation · :name', [':name' => $folder->getName()]),
        }, 0, 255);
        $draft = $this->draft->write($folder, $user, $goal, $title);

        $presentation = new ClientPresentationEntity($workspace, $user, $folder, $title, $draft['content']);
        $presentation->setMetadata(['template' => PresentationDraft::GOALS[$goal] ?? 'blank', 'goal' => $goal, 'drafted' => $draft['written'] && $goal !== 'blank', 'draft_credits' => $draft['credits']]);
        $this->presentations->add($presentation);
        $link = new WorkFolderLinkEntity($folder, WorkFolderLinkType::CLIENT_PRESENTATION, $presentation->getId(), $user);
        $link->setTitle($title);
        $this->links->add($link);
        $this->presentations->flush();

        return new JsonResponse(
            ['written' => $draft['written']] + (new ClientPresentationResource($presentation, [], []))->jsonSerialize(),
            StatusCode::CREATED,
        );
    }
}
