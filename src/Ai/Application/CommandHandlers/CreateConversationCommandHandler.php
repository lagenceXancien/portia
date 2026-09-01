<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\CreateConversationCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Billing\Domain\Services\BillingService;
use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class CreateConversationCommandHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepo,
        private WorkspaceRepositoryInterface $wsRepo,
        private LibraryItemRepositoryInterface $repo,
        private BillingService $billing,

        #[Inject('option.features.chat.temporary_chat.retention_days')]
        private int $retentionDays = 1,
    ) {}

    /**
     * @throws WorkspaceNotFoundException
     * @throws InsufficientCreditsException
     */
    public function handle(CreateConversationCommand $cmd): ConversationEntity
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $this->billing->assertCanConsume($ws);

        $entity = new ConversationEntity(
            $ws,
            $user
        );

        if ($cmd->temporary) {
            $days = max(1, $this->retentionDays);
            $entity->setExpiresAt(new DateTimeImmutable("+{$days} days"));
        }

        $this->repo->add($entity);

        return $entity;
    }
}
