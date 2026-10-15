<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Services\Titler;
use Ai\Application\Commands\GenerateTranscriptionCommand;
use Ai\Application\Services\AudioTranscriptionService;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Ai\Infrastructure\Services\CostCalculator;
use Ramsey\Uuid\Uuid;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class GenerateTranscriptionCommandHandler
{
    public function __construct(
        private Titler $titler,
        private AiServiceFactoryInterface $factory,
        private WorkspaceRepositoryInterface $wsRepo,
        private UserRepositoryInterface $userRepo,
        private LibraryItemRepositoryInterface $repo,
        private BillingService $billing,
        private AudioTranscriptionService $audio,
        private ?CreditReservationService $reservations = null,
        private ?CostCalculator $costCalculator = null,
        private ?\Ai\Application\Services\ModelGate $models = null,
        private PrivateModeContext $privateMode = new PrivateModeContext(),
    ) {
    }

    public function handle(GenerateTranscriptionCommand $cmd): TranscriptionEntity
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $this->billing->assertCanConsume($ws, $cmd->model);
        $this->models?->assertUsable($cmd->model);

        // Ranger l'audio, le transcrire et le facturer vit dans un seul
        // service, partagé avec la dictée du chat et du mode agent. Ce qui
        // suit — le titre, l'entité de transcription — appartient à cette
        // application, et à elle seule.
        $correlation = Uuid::uuid7()->toString();
        $audio = $this->audio->transcribe(
            $cmd->file,
            $ws,
            $cmd->model,
            'transcription',
            'transcriptions',
            $correlation,
            $user,
            $cmd->params,
            meeting: true,
        );

        $titleReservation = null;
        try {
            $titleModel = $this->titler->getModel();
            $titleReservation = $this->reserve($ws, $titleModel, 'title', $correlation);
            $titleResp = $this->titler->generate(
                new Content($audio->transcription->text),
                $user->getLanguage()
            );
            $this->settle($titleReservation, $ws, $titleResp->cost, $titleModel);

            $entity = new TranscriptionEntity(
                $ws,
                $user,
                $audio->file,
                $titleResp->title,
                $audio->transcription,
                $cmd->model,
                RequestParams::fromArray($cmd->params),
                new CreditCount(
                    (float) $audio->cost->value + (float) $titleResp->cost->value
                )
            );

            $this->privateMode->apply($entity);
            $this->repo->add($entity);
            if ($this->reservations === null) {
                $this->billing->consume($ws, $audio->cost, $cmd->model);
                $this->billing->consume($ws, $titleResp->cost, $titleModel);
            }

            return $entity;
        } catch (Throwable $th) {
            // La transcription est passée, pas la suite : l'audio rangé pour
            // elle n'a plus de raison d'exister.
            $this->reservations?->release($titleReservation, $ws);
            $audio->discard();

            throw $th;
        }
    }

    private function reserve(
        WorkspaceEntity $workspace,
        Model $model,
        string $operation,
        string $correlation,
    ): ?string {
        if ($this->reservations === null || $this->costCalculator === null) {
            return null;
        }

        return $this->reservations->reserve(
            $workspace,
            $this->costCalculator->estimate($model),
            $model,
            $operation,
            $correlation
        );
    }

    private function settle(
        ?string $reservation,
        WorkspaceEntity $workspace,
        CreditCount $cost,
        Model $model,
    ): void {
        $this->reservations?->settle($reservation, $workspace, $cost, $model);
    }
}
