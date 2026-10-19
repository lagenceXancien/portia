<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Services\Titler;
use Ai\Application\Commands\GenerateClassificationCommand;
use Ai\Application\Services\OptionalTitleGenerator;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\Classification\ClassificationServiceInterface;
use Ai\Domain\Entities\ClassificationEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateClassificationCommandHandler
{
    public function __construct(
        private Titler $titler,
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private UserRepositoryInterface $userRepo,
        private LibraryItemRepositoryInterface $repo,
        private BillingService $billing,
        private ?OptionalTitleGenerator $titles = null,
        private PrivateModeContext $privateMode = new PrivateModeContext(),
    ) {}

    public function handle(
        GenerateClassificationCommand $cmd
    ): ClassificationEntity {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $this->billing->assertCanConsume($ws, $cmd->model);

        $service = $this->factory->create(
            ClassificationServiceInterface::class,
            $cmd->model
        );

        $resp = $service->generateClassification(
            $cmd->model,
            $cmd->input
        );

        // The classification already exists and has already been paid for at
        // the provider. A title is worth an attempt, never the result.
        $titleResp = ($this->titles ??= new OptionalTitleGenerator($this->titler))
            ->generate($ws, new Content($cmd->input), $user->getLanguage());

        $title = $titleResp?->title ?? new Title();

        /** @var CreditCount */
        $cost = $resp->cost;
        $cost = new CreditCount(
            (float) $cost->value + (float) ($titleResp?->cost->value ?? 0)
        );

        $entity = new ClassificationEntity(
            $ws,
            $user,
            $title,
            $resp->classification,
            $cmd->model,
            RequestParams::fromArray([
                'input' => $cmd->input,
            ]),
            $cost
        );

        $this->privateMode->apply($entity);
        $this->repo->add($entity);
        $this->billing->consume($ws, $cost, $cmd->model);

        return $entity;
    }
}
