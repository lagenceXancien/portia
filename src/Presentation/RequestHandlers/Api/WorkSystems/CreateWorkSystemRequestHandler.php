<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkSystems;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\WorkSystems\WorkSystemApplyService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateWorkSystemRequestHandler extends WorkSystemsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkSystemApplyService $applyService
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'blueprint' => 'required|array',
            'root_folder_id' => 'sometimes|nullable|uuid',
        ]);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $workspace);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (array) $request->getParsedBody();

        try {
            $result = $this->applyService->apply(
                $workspace,
                $user,
                $this->arrayPayload($payload['blueprint']),
                $this->rootFromPayload($payload, $workspace)
            );
        } catch (InvalidArgumentException $th) {
            throw new ValidationException(
                'Invalid work system blueprint.',
                'blueprint',
                previous: $th,
            );
        }

        return new JsonResponse($result, StatusCode::CREATED);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function rootFromPayload(array $payload, WorkspaceEntity $workspace): ?WorkFolderEntity
    {
        $id = trim((string) ($payload['root_folder_id'] ?? ''));
        if ($id === '') {
            return null;
        }

        try {
            $folder = $this->folders->ofId(new Id($id));
        } catch (WorkFolderNotFoundException $th) {
            throw new ValidationException('Root work folder was not found.', 'root_folder_id', previous: $th);
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new ValidationException('Root work folder was not found.', 'root_folder_id');
        }

        return $folder;
    }

    /**
     * @return array<string,mixed>
     */
    private function arrayPayload(mixed $value): array
    {
        $decoded = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
