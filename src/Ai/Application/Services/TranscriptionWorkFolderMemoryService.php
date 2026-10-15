<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Billing\Domain\Services\WorkspaceCreditLedger;

final class TranscriptionWorkFolderMemoryService
{
    use BuildsTranscriptionLiveCaptureContext;

    private const CONTEXT_LIMIT = 35000;

    public function __construct(
        private WorkFolderItemRepositoryInterface $items,
        private AiServiceFactoryInterface $factory,
        private EventDispatcherInterface $events,
        private LibraryItemReadPolicy $libraryReadPolicy,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?WorkspaceCreditLedger $ledger = null,
    ) {
    }

    public function createMemoryItem(
        TranscriptionEntity $transcription,
        WorkFolderEntity $folder,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?string $title = null,
    ): WorkFolderItemEntity {
        if (
            !$folder->getWorkspace()->getId()->equals($workspace->getId())
            || !$this->libraryReadPolicy->isGranted($user, $transcription, $workspace)
        ) {
            throw new LibraryItemNotFoundException($transcription->getId());
        }

        $model = $this->writerModel($workspace);
        $this->assertCanGenerate($workspace, $model);

        $content = $this->generate($model, $this->prompt($transcription, $folder));
        $item = new WorkFolderItemEntity(
            $folder,
            WorkFolderItemType::NOTE,
            $this->itemTitle($transcription, $title),
            $user
        );

        $item
            ->setBody($content['text'])
            ->setMetadata([
                'source_type' => 'transcription',
                'source_transcription_id' => (string) $transcription->getId(),
                'source_title' => (string) ($transcription->getTitle()->value ?? ''),
                'tool' => 'transcriber',
                'action' => 'summary',
                'summary_kind' => 'folder_memory',
                'generated_by_ai' => true,
                'work_folder_id' => (string) $folder->getId(),
            ]);

        $this->items->add($item);
        $this->debit($workspace, $content['cost']);
        $this->events->dispatch(new CreditUsageEvent($workspace, $content['cost']));
        $this->items->flush();

        return $item;
    }

    private function writerModel(WorkspaceEntity $workspace): Model
    {
        return $workspace->getSubscription()
            ? $workspace->getSubscription()->getPlan()->getConfig()->writer->model
            : new Model('gpt-3.5-turbo');
    }

    /**
     * @throws InsufficientCreditsException
     * @throws ModelNotAccessibleException
     */
    private function assertCanGenerate(WorkspaceEntity $workspace, Model $model): void
    {
        if (
            !is_null($workspace->getTotalCreditCount()->value)
            && (float) $workspace->getTotalCreditCount()->value <= 0
        ) {
            throw new InsufficientCreditsException();
        }

        if (!$workspace->isModelGranted($model)) {
            throw new ModelNotAccessibleException($model);
        }
    }

    /**
     * @return array{text:string,cost:CreditCount}
     */
    private function generate(Model $model, string $prompt): array
    {
        $service = $this->factory->create(CompletionServiceInterface::class, $model);
        $generator = $service->generateCompletion($model, [
            'prompt' => $prompt,
            'temperature' => 0.2,
        ]);

        $text = '';
        $streamCost = null;
        foreach ($generator as $chunk) {
            if ($chunk instanceof TextDeltaPart) {
                $text .= $chunk->delta;
            } elseif ($chunk instanceof UsagePart) {
                $streamCost = $chunk->cost;
            } elseif ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                $text .= (string) $chunk->data;
            }
        }

        $cost = $streamCost ?? $generator->getReturn();
        if (!$cost instanceof CreditCount) {
            $cost = new CreditCount(0);
        }

        $text = trim($text);
        if ($text === '') {
            throw new ApiException(
                'The AI provider returned an empty transcription folder memory.'
            );
        }

        return [
            'text' => $text,
            'cost' => $cost,
        ];
    }

    private function prompt(TranscriptionEntity $transcription, WorkFolderEntity $folder): string
    {
        $captureContext = $this->liveCaptureContext($transcription);

        return trim(sprintf(
            "You are Avatawork's folder memory assistant.\n\nOutput contract:\n- Return only clean plain text, not Markdown or HTML.\n- Keep the same language as the transcription.\n- Transform the raw transcript into reusable folder memory that is easy for a human to read.\n- Use short plain section titles, blank lines, and dash bullets.\n- Do not use Markdown symbols such as #, ##, **, _, or backticks.\n- Use only facts present in the transcription and explicit folder context.\n- Do not invent names, dates, commitments, owners, or numbers.\n- Preserve important nuance; remove filler, repetitions, and transcription noise.\n- Mention timestamps only when they help verify an important point.\n- Live capture notes and markers are attention cues; every factual claim must remain verifiable in the transcription.\n\nRecommended structure:\nSynthese\n\nPoints importants\n- ...\n\nDecisions\n- ...\n\nActions ou suites possibles\n- ...\n\nQuestions ouvertes\n- ...\n\nFolder context:\n- Name: %s\n- Type: %s\n- Summary: %s\n- Parent folder: %s\n\nTranscription title: %s\nLive capture context:\n%s\n\nTranscription:\n<<<TRANSCRIPTION\n%s\nTRANSCRIPTION>>>",
            $folder->getName(),
            $folder->getType()->value,
            $folder->getSummary() ?: 'Not specified',
            $folder->getParent()?->getName() ?: 'None',
            $transcription->getTitle()->value ?? 'Untitled transcription',
            $captureContext !== '' ? $captureContext : 'None.',
            $this->transcriptionContext($transcription)
        ));
    }

    private function transcriptionContext(TranscriptionEntity $transcription): string
    {
        $content = $transcription->getContent();
        $lines = [];

        foreach ($content->segments as $segment) {
            $text = trim((string) ($segment['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $lines[] = sprintf(
                '[%s] %s',
                $this->formatTimestamp((float) ($segment['start'] ?? 0)),
                $text
            );
        }

        $context = trim(implode("\n", $lines));
        if ($context === '') {
            $context = trim($content->text);
        }

        return $this->limitContext($context);
    }

    private function limitContext(string $context): string
    {
        if (mb_strlen($context) <= self::CONTEXT_LIMIT) {
            return $context;
        }

        $headLength = (int) floor(self::CONTEXT_LIMIT * 0.55);
        $tailLength = self::CONTEXT_LIMIT - $headLength;

        return trim(mb_substr($context, 0, $headLength))
            . "\n\n[Middle of the transcription omitted because it exceeded the context limit.]\n\n"
            . trim(mb_substr($context, -$tailLength));
    }

    private function formatTimestamp(float $seconds): string
    {
        $seconds = max(0, (int) floor($seconds));
        $hours = (int) floor($seconds / 3600);
        $minutes = (int) floor(($seconds % 3600) / 60);
        $remaining = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $minutes, $remaining);
        }

        return sprintf('%02d:%02d', $minutes, $remaining);
    }

    private function itemTitle(TranscriptionEntity $transcription, ?string $title): string
    {
        $title = trim((string) $title);
        if ($title !== '') {
            return $title;
        }

        return sprintf(
            'Synthese - %s',
            trim((string) ($transcription->getTitle()->value ?? 'Transcription'))
        );
    }

    /** Every debit goes through the credit ledger, which locks the workspace row (C2-31). */
    private function debit(WorkspaceEntity $workspace, CreditCount $cost): void
    {
        if ($this->ledger === null) {
            $workspace->deductCredit($cost, $this->negativeBalance);

            return;
        }

        $this->ledger->apply($workspace, function () use ($workspace, $cost): void {
            $workspace->deductCredit($cost, $this->negativeBalance);
        });
    }
}
