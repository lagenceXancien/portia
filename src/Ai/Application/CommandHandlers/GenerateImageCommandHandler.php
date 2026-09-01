<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\Title\TitleServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\Services\BillingService;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateImageCommandHandler
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private UserRepositoryInterface $userRepo,
        private LibraryItemRepositoryInterface $repo,
        private BillingService $billing,
        private LibraryItemReadPolicy $libraryReadPolicy,
    ) {
    }

    public function handle(GenerateImageCommand $cmd): ImageEntity
    {
        ini_set('max_execution_time', '0');

        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $this->assertSourceImageIsReadable($cmd, $ws, $user);

        if (!$ws->isModelGranted($cmd->model)) {
            throw new ModelNotAccessibleException($cmd->model);
        }

        $this->billing->assertCanConsume($ws, $cmd->model);

        $service = $this->factory->create(
            ImageServiceInterface::class,
            $cmd->model
        );

        $entity = $service->generateImage(
            $ws,
            $user,
            $cmd->model,
            $cmd->params
        );

        if ($cmd->title !== null) {
            $entity->setTitle($cmd->title);
        } elseif (is_null($entity->getTitle()->value) && isset($cmd->params['prompt'])) {
            $service = $this->factory->create(
                TitleServiceInterface::class,
                $ws->getSubscription()
                    ? $ws->getSubscription()->getPlan()->getConfig()->titler->model
                    : new Model('gpt-3.5-turbo')
            );

            $content = new Content($cmd->params['prompt']);
            $titleResp = $service->generateTitle(
                $content,
                $ws->getSubscription()
                    ? $ws->getSubscription()->getPlan()->getConfig()->titler->model
                    : new Model('gpt-3.5-turbo')
            );

            $entity->setTitle($titleResp->title);
            $entity->addCost($titleResp->cost);
        }

        $this->repo->add($entity);
        if ($entity->getCost()->value > 0) {
            $this->billing->consume($ws, $entity->getCost(), $cmd->model);
        }

        return $entity;
    }

    private function assertSourceImageIsReadable(
        GenerateImageCommand $cmd,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $sourceId = trim((string) ($cmd->params['source_image_id'] ?? ''));
        if ($sourceId === '') {
            return;
        }

        $id = new Id($sourceId);
        $source = $this->repo->ofId($id);
        if (
            !$source instanceof ImageEntity
            || !$this->libraryReadPolicy->isGranted($user, $source, $workspace)
        ) {
            throw new LibraryItemNotFoundException($id);
        }
    }
}
