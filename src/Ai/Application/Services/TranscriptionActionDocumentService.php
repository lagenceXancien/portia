<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Domain\ValueObjects\Token;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Billing\Domain\Services\WorkspaceCreditLedger;

final class TranscriptionActionDocumentService
{
    use BuildsTranscriptionLiveCaptureContext;

    private const CONTEXT_LIMIT = 35000;

    private EditorDocumentFormatter $formatter;

    public function __construct(
        private LibraryItemRepositoryInterface $documents,
        private AiServiceFactoryInterface $factory,
        private EntityManagerInterface $em,
        private EventDispatcherInterface $events,
        private LibraryItemReadPolicy $libraryReadPolicy,
        ?EditorDocumentFormatter $formatter = null,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?WorkspaceCreditLedger $ledger = null,
    ) {
        $this->formatter = $formatter ?? new EditorDocumentFormatter();
    }

    /**
     * @return array{document:DocumentEntity,created:bool}
     */
    public function createOrFind(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): array {
        if (!$this->libraryReadPolicy->isGranted($user, $transcription, $workspace)) {
            throw new LibraryItemNotFoundException($transcription->getId());
        }

        $externalId = $this->externalId($transcription, $action, $user);

        try {
            $existing = $this->documents->ofExternalId($externalId);
            if ($existing instanceof DocumentEntity) {
                if ($this->repairGeneratedEditorValue($existing)) {
                    $this->em->flush();
                }

                return [
                    'document' => $existing,
                    'created' => false,
                ];
            }
        } catch (LibraryItemNotFoundException) {
        }

        $model = $this->writerModel($workspace);
        $this->assertCanGenerate($workspace, $model);

        $content = $this->generate($model, $this->prompt(
            $transcription,
            $action
        ));

        $document = new DocumentEntity(
            $workspace,
            $user,
            $model,
            new Title($this->documentTitle($transcription, $action)),
            requestParams: RequestParams::fromArray([
                'source_type' => 'transcription',
                'source_transcription_id' => (string) $transcription->getId(),
                'transcription_action' => $action->value,
            ]),
            cost: $content['cost']
        );
        $document->setExternalId($externalId);
        $document->setContent(new Content($content['text']));
        $document->setEditorValue($this->formatter->markdownToEditorValue($content['text']));
        $document
            ->addMeta('source_type', 'transcription')
            ->addMeta('source_transcription_id', (string) $transcription->getId())
            ->addMeta('source_title', (string) ($transcription->getTitle()->value ?? ''))
            ->addMeta('transcription_action', $action->value);

        $this->documents->add($document);
        $this->debit($workspace, $content['cost']);
        $this->events->dispatch(new CreditUsageEvent($workspace, $content['cost']));
        $this->em->flush();

        return [
            'document' => $document,
            'created' => true,
        ];
    }

    private function repairGeneratedEditorValue(DocumentEntity $document): bool
    {
        if ($document->getEditorVersion() > 1) {
            return false;
        }

        $content = (string) ($document->getContent()->value ?? '');
        if (!$this->containsMarkdownTable($content)) {
            return false;
        }

        $editorValue = $this->formatter->normalizeEditorValue($document->getEditorValue());
        foreach ($editorValue['blocks'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'table') {
                return false;
            }
        }

        $document->setEditorValue($this->formatter->markdownToEditorValue($content));
        return true;
    }

    private function containsMarkdownTable(string $markdown): bool
    {
        return preg_match('/^\s*\|.+\|\s*$/m', $markdown) === 1
            && preg_match('/^\s*\|[\s:|-]+\|\s*$/m', $markdown) === 1;
    }

    private function externalId(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        UserEntity $user,
    ): ExternalId {
        return new ExternalId(sprintf(
            'editor:transcription:%s:action:%s:user:%s',
            $transcription->getId(),
            $action->value,
            $user->getId()
        ));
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
    private function generate(
        Model $model,
        string $prompt,
    ): array {
        $service = $this->factory->create(CompletionServiceInterface::class, $model);
        $generator = $service->generateCompletion($model, [
            'prompt' => $prompt,
            'temperature' => 0.3,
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
                'The AI provider returned an empty transcription action document.'
            );
        }

        return [
            'text' => $text,
            'cost' => $cost,
        ];
    }

    private function prompt(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
    ): string {
        $source = $this->transcriptionContext($transcription);
        $captureContext = $this->liveCaptureContext($transcription);

        return trim(sprintf(
            "You are Avatawork's transcription workspace assistant.\n\nOutput contract:\n- Return only final Markdown.\n- Keep the same language as the transcription unless the task explicitly requires another language.\n- Use only facts present in the transcription.\n- Do not invent names, dates, commitments, owners, or numbers.\n- Mention timestamps when they help verify a claim.\n- Live capture notes and markers are attention cues; every factual claim must remain verifiable in the transcription.\n\nDocument title: %s\nAction: %s\nTask:\n%s\n\nLive capture context:\n%s\n\nTranscription:\n<<<TRANSCRIPTION\n%s\nTRANSCRIPTION>>>",
            $transcription->getTitle()->value ?? 'Untitled transcription',
            $action->value,
            $action->promptTask(),
            $captureContext !== '' ? $captureContext : 'None.',
            $source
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

    private function documentTitle(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
    ): string {
        $title = trim((string) ($transcription->getTitle()->value ?? 'Untitled transcription'));

        return sprintf('%s - %s', $action->label(), $title);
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
