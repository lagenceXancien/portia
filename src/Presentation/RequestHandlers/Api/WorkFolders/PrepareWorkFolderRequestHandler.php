<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProjectPreparation;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * « Préparer le projet avec l'IA » (lot 9 of « Projets »), right after « Nouveau projet »: the tasks and the first
 * text the AI proposes are in the project; the window lists them, ticked, for the person to remove what they do not
 * keep, with the endpoints that remove a task or a creation.
 */
#[Route(path: '/[uuid:id]/preparation', method: RequestMethod::POST)]
final class PrepareWorkFolderRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ProjectPreparation $preparation,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $project = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_EDIT);
        if (!$project->isProjet()) {
            throw new HttpException(__('Only a project can be prepared with the AI.'), StatusCode::UNPROCESSABLE_ENTITY, 'id');
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        try {
            $prepared = $this->preparation->prepare($project, $user);
        } catch (InsufficientCreditsException $th) {
            throw new HttpException(__('Not enough credits left to prepare the project.'), StatusCode::FORBIDDEN, previous: $th, errorCode: 'insufficient_credits');
        } catch (ModelNotAccessibleException $th) {
            throw new HttpException(__('Your plan does not include the AI that prepares projects.'), StatusCode::FORBIDDEN, previous: $th, errorCode: 'model_not_accessible');
        } catch (Throwable $th) {
            // An answer that cannot be used is not debited (ProjectPreparation).
            throw new HttpException(__('The AI could not prepare the project. Nothing was debited.'), StatusCode::BAD_GATEWAY, previous: $th, errorCode: 'preparation_failed');
        }

        $text = $prepared['text'];

        return new JsonResponse([
            'object' => 'project_preparation',
            'credits' => (float) $prepared['price']->value,
            'text' => [
                'id' => (string) $text->getId(),
                'title' => $text->getTitle()->value,
                'excerpt' => mb_substr(trim((string) preg_replace('/[#*_>`\[\]]+|\s+/u', ' ', (string) $text->getContent()->value)), 0, 220),
            ],
            'tasks' => array_map(fn ($task) => ['id' => (string) $task->getId(), 'title' => $task->getTitle()], $prepared['tasks']),
        ], StatusCode::CREATED);
    }
}
