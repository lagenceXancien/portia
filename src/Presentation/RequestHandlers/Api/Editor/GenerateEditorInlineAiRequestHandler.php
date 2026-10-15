<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Generator;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\EventStream\Streamer;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\Response;
use Presentation\Validation\Validator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Workspace\Domain\Entities\WorkspaceEntity;
use Billing\Domain\Services\WorkspaceCreditLedger;

#[Route(path: '/[uuid:id]/inline-ai', method: RequestMethod::POST)]
class GenerateEditorInlineAiRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private AiServiceFactoryInterface $factory,
        private Streamer $streamer,
        private EntityManagerInterface $em,
        private EventDispatcherInterface $events,
        private WorkspaceModelAccessService $modelAccess,

        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'action' => 'required|string|max:80',
            'selection' => 'sometimes|nullable|string',
            'block_markdown' => 'sometimes|nullable|string',
            'document_context' => 'sometimes|nullable|string',
            'instruction' => 'sometimes|nullable|string',
            'model' => 'sometimes|nullable|string',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_EDIT
        );
        $payload = (object) $request->getParsedBody();
        $model = $this->resolveModel(
            (string) ($payload->model ?? $document->getModel()->value ?? ''),
            $document->getWorkspace()
        );

        $generator = $this->generate($model, [
            'action' => (string) $payload->action,
            'selection' => (string) ($payload->selection ?? ''),
            'block' => (string) ($payload->block_markdown ?? ''),
            'document' => (string) ($payload->document_context ?? $document->getContent()->value ?? ''),
            'instruction' => (string) ($payload->instruction ?? ''),
            'title' => (string) ($document->getTitle()->value ?? ''),
        ], $document->getWorkspace());

        $response = (new Response())
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('Connection', 'keep-alive')
            ->withHeader('X-Accel-Buffering', 'no');

        return $response->withBody(
            new CallbackStream($this->callback(...), $generator)
        );
    }

    private function resolveModel(string $preferred, WorkspaceEntity $workspace): Model
    {
        $preferred = trim($preferred);

        if (
            $preferred !== ''
            && $this->modelAccess->isAccessible($workspace, $preferred, 'llm')
        ) {
            return new Model($preferred);
        }

        $models = $this->modelAccess->getAccessibleKeys($workspace, 'llm');
        foreach ($models as $model) {
            if (is_string($model) && trim($model) !== '') {
                return new Model(trim($model));
            }
        }

        return new Model('gpt-3.5-turbo');
    }

    /**
     * @return Generator<int,Chunk>
     */
    private function generate(Model $model, array $context, WorkspaceEntity $workspace): Generator
    {
        $prompt = $this->buildPrompt($context);
        $service = $this->factory->create(CompletionServiceInterface::class, $model);

        $generator = $service->generateCompletion($model, [
            'prompt' => $prompt,
            'temperature' => 0.4,
        ]);

        $cost = yield from $generator;

        if ($cost instanceof CreditCount) {
            $this->debit($workspace, $cost);
            $this->events->dispatch(new CreditUsageEvent($workspace, $cost));
            $this->em->flush();
        }
    }

    /**
     * @param Generator<int,Chunk> $generator
     */
    private function callback(Generator $generator): void
    {
        $this->streamer->stream($generator);
    }

    private function buildPrompt(array $context): string
    {
        $action = (string) $context['action'];
        $selection = trim((string) $context['selection']);
        $block = trim((string) $context['block']);
        $target = $selection !== '' ? $selection : $block;
        $task = $this->taskForAction($action);

        return trim(sprintf(
            "You are Avatawork's inline document editor. Your response is inserted directly into the document.\n\nOutput contract:\n- Return only the final Markdown text.\n- Do not add labels, prefixes, titles, explanations, quotes, or code fences.\n- Never start with words like \"Content:\", \"Contenu :\", \"Result:\", \"Resultat :\", \"Texte :\", or \"Voici\".\n- Keep the same language as the target text unless the instruction explicitly asks for translation.\n- Preserve the meaning and formatting style unless the action requires a change.\n\nAction: %s\nTask: %s\nCustom instruction: %s\nDocument title: %s\n\nTarget text to edit:\n<<<TARGET\n%s\nTARGET>>>\n\nCurrent block Markdown:\n<<<BLOCK\n%s\nBLOCK>>>\n\nDocument Markdown context, for reference only:\n<<<DOCUMENT\n%s\nDOCUMENT>>>",
            $action,
            $task,
            $context['instruction'],
            $context['title'],
            $target,
            $block,
            $context['document']
        ));
    }

    private function taskForAction(string $action): string
    {
        return match ($action) {
            'improve' => 'Improve the target text for clarity, flow, and style without changing its meaning.',
            'longer' => 'Expand the target text with useful detail while keeping it coherent.',
            'shorter' => 'Make the target text shorter and sharper while preserving the core meaning.',
            'fix' => 'Fix spelling, grammar, punctuation, and awkward phrasing only.',
            'simplify' => 'Simplify the target text so it is easier to understand.',
            'translate' => 'Translate the target text according to the custom instruction. If no target language is provided, translate it to French.',
            'continue' => 'Continue writing after the target text. Do not repeat the target text.',
            default => 'Follow the custom instruction for the target text.',
        };
    }

    /** Every debit goes through the credit ledger, which locks the workspace row (C2-31). */
    private function debit(WorkspaceEntity $workspace, CreditCount $cost): void
    {
        (new WorkspaceCreditLedger($this->em))->apply($workspace, function () use ($workspace, $cost): void {
            $workspace->deductCredit($cost, $this->negativeBalance);
        });
    }
}
