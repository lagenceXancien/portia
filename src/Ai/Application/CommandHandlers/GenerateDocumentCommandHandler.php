<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\GenerateDocumentCommand;
use Ai\Application\Services\SelectedSourceContextBuilder;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Title\TitleServiceInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Token;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Application\Services\AccessibleDataUnitResolver;
use Easy\Container\Attributes\Inject;
use Generator;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderContextBuilder;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

class GenerateDocumentCommandHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepo,
        private WorkspaceRepositoryInterface $wsRepo,
        private PresetRepositoryInterface $pRepo,
        private LibraryItemRepositoryInterface $repo,
        private WorkFolderRepositoryInterface $workFolders,
        private AccessibleDataUnitResolver $dataUnitResolver,

        private ParserService $parser,
        private AiServiceFactoryInterface $factory,
        private SelectedSourceContextBuilder $sourceContextBuilder,
        private WorkFolderContextBuilder $workFolderContextBuilder,
        private EventDispatcherInterface $dispatcher,

        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,

        private ?BillingService $billing = null,
    ) {}

    /**
     * @return Generator<int,TextDeltaPart,null,DocumentEntity>
     * @throws WorkspaceNotFoundException
     * @throws UserNotFoundException
     * @throws PresetNotFoundException
     * @throws InsufficientCreditsException
     * @throws ApiException
     * @throws DomainException
     */
    public function handle(GenerateDocumentCommand $cmd): Generator
    {
        $ws = $cmd->workspace instanceof WorkspaceEntity
            ? $cmd->workspace
            : $this->wsRepo->ofId($cmd->workspace);

        $user = $cmd->user instanceof UserEntity
            ? $cmd->user
            : $this->userRepo->ofId($cmd->user);

        $preset = null;
        if ($cmd->prompt instanceof Id) {
            $cmd->prompt = $this->pRepo->ofId($cmd->prompt);
        }

        if ($cmd->prompt instanceof PresetEntity) {
            $preset = $cmd->prompt;

            $cmd->prompt = $this->parser->fillTemplate(
                $cmd->prompt->getTemplate()->value,
                $cmd->params
            );
        }

        if (!$ws->isModelGranted($cmd->model)) {
            throw new ModelNotAccessibleException($cmd->model);
        }

        $sourceContextCost = new CreditCount(0);
        if ($cmd->sourceId) {
            $source = $this->dataUnitResolver->resolve(
                $cmd->sourceId,
                $ws,
                $user
            );

            if ($source && is_string($cmd->prompt)) {
                $context = $this->sourceContextBuilder->build(
                    $cmd->prompt,
                    $cmd->params,
                    $source
                );

                $cmd->prompt = $context['prompt'];
                $sourceContextCost = $context['cost'];
                $cmd->params['source_id'] = (string) $source->getId()->getValue();
            } else {
                unset($cmd->params['source_id']);
            }
        }

        if ($cmd->workFolderId && is_string($cmd->prompt)) {
            $this->applyWorkFolderContext($cmd, $ws);
        } else {
            unset($cmd->params['work_folder_id']);
        }

        $service = $this->factory->create(
            CompletionServiceInterface::class,
            $cmd->model
        );

        $params = $cmd->params;
        $params['prompt'] = $cmd->prompt;
        $resp = $service->generateCompletion($cmd->model, $params);

        $content = '';
        $streamCost = null;
        foreach ($resp as $chunk) {
            if ($chunk instanceof TextDeltaPart) {
                $content .= $chunk->delta;
            } elseif ($chunk instanceof UsagePart) {
                $streamCost = $chunk->cost;
            } elseif ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                $content .= $chunk->data->value;
            }

            yield $chunk;
        }

        $service = $this->factory->create(
            TitleServiceInterface::class,
            $ws->getSubscription()
                ? $ws->getSubscription()->getPlan()->getConfig()->titler->model
                : new Model('gpt-3.5-turbo')
        );

        $content = new Content($content);
        $titleResp = $service->generateTitle(
            $content,
            $ws->getSubscription()
                ? $ws->getSubscription()->getPlan()->getConfig()->titler->model
                : new Model('gpt-3.5-turbo')
        );

        /** @var CreditCount */
        $cost = $streamCost ?? $resp->getReturn();
        $cost = new CreditCount(
            (float) $cost->value
                + (float) $titleResp->cost->value
                + (float) $sourceContextCost->value
        );

        $entity = new DocumentEntity(
            $ws,
            $user,
            $cmd->model,
            $titleResp->title,
            $preset,
            RequestParams::fromArray($cmd->params),
            $cost
        );
        $entity->setContent($content);
        $this->repo->add($entity);
        if ($this->billing !== null) {
            $this->billing->consume($ws, $cost, $cmd->model);
        } else {
            $ws->deductCredit($cost, $this->negativeBalance);
            $this->dispatcher->dispatch(new CreditUsageEvent($ws, $cost));
        }

        return $entity;
    }

    private function applyWorkFolderContext(
        GenerateDocumentCommand $cmd,
        WorkspaceEntity $workspace
    ): void {
        if (!$cmd->workFolderId || !is_string($cmd->prompt)) {
            unset($cmd->params['work_folder_id']);
            return;
        }

        try {
            $folder = $this->workFolders->ofId($cmd->workFolderId);
        } catch (WorkFolderNotFoundException) {
            unset($cmd->params['work_folder_id']);
            return;
        }

        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            unset($cmd->params['work_folder_id']);
            return;
        }

        $context = $this->workFolderContextBuilder->build($folder);
        $contextText = json_encode(
            $context,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        if (!$contextText) {
            unset($cmd->params['work_folder_id']);
            return;
        }

        $cmd->prompt = implode("\n\n", [
            'Use this Avatawork work folder context as private working context for the generation.',
            'Do not reproduce this context block verbatim in the final document. Use it only to make the output more relevant and accurate. If the folder data is incomplete, say what is missing instead of inventing it.',
            "Work folder context:\n" . $contextText,
            "User generation request:\n" . $cmd->prompt,
        ]);
        $cmd->params['work_folder_id'] = (string) $folder->getId();
    }
}
