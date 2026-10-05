<?php

declare(strict_types=1);

namespace WorkFolder\Application\WorkSystems;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\EventDispatcher\EventDispatcherInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Billing\Domain\Services\WorkspaceCreditLedger;

final class WorkSystemBlueprintGenerator
{
    public function __construct(
        private BlockRegistry $registry,
        private WorkSystemBlueprintValidator $validator,
        private AiServiceFactoryInterface $factory,
        private EventDispatcherInterface $events,
        private EntityManagerInterface $em,

        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?WorkspaceCreditLedger $ledger = null,
    ) {
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function generate(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $input,
        ?WorkFolderEntity $rootFolder = null
    ): array {
        $model = $this->writerModel($workspace);
        $this->assertCanGenerate($workspace, $model);

        $service = $this->factory->create(CompletionServiceInterface::class, $model);
        $generator = $service->generateCompletion($model, [
            'prompt' => $this->prompt($input, $rootFolder),
            'temperature' => 0.2,
        ]);

        $text = '';
        foreach ($generator as $chunk) {
            if ($chunk->data instanceof Token) {
                $text .= (string) $chunk->data;
            }
        }

        $cost = $generator->getReturn();
        if (!$cost instanceof CreditCount) {
            $cost = new CreditCount(0);
        }

        $this->debit($workspace, $cost);
        $this->events->dispatch(new CreditUsageEvent($workspace, $cost));
        $this->em->flush();

        return $this->validator->validate($this->extractJson($text));
    }

    private function writerModel(WorkspaceEntity $workspace): Model
    {
        return $workspace->getSubscription()
            ? $workspace->getSubscription()->getPlan()->getConfig()->writer->model
            : new Model('gpt-3.5-turbo');
    }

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
     * @param array<string,mixed> $input
     */
    private function prompt(array $input, ?WorkFolderEntity $rootFolder): string
    {
        $catalog = json_encode(
            $this->registry->definitions(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ) ?: '[]';

        $request = json_encode(
            [
                'profile' => (string) ($input['profile'] ?? ''),
                'root_name' => (string) ($input['root_name'] ?? ''),
                'context' => (string) ($input['context'] ?? ''),
                'deadline' => (string) ($input['deadline'] ?? ''),
                'prompt' => (string) ($input['prompt'] ?? ''),
                'existing_root' => $rootFolder ? [
                    'id' => (string) $rootFolder->getId(),
                    'name' => $rootFolder->getName(),
                    'summary' => $rootFolder->getSummary(),
                    'type' => $rootFolder->getType()->value,
                ] : null,
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '{}';

        return <<<PROMPT
You are Avatawork's work system architect.

Create a reusable work system blueprint from the user's request.

Return JSON only. Do not add Markdown, code fences, commentary, or explanations.

Required JSON shape:
{
  "version": "work_system.blueprint.v1",
  "title": "Short system title",
  "summary": "Useful one paragraph summary",
  "profile": "User profile or audience",
  "root": {
    "type": "system_root",
    "name": "Root work system name",
    "summary": "Stable context"
  },
  "blocks": [
    {
      "key": "stable_unique_key",
      "type": "phase|task|checklist|note|document|deliverable|contact_role|deadline|decision|risk|resource",
      "title": "Human readable title",
      "description": "Actionable detail",
      "parent_key": "phase key when useful",
      "due_at": "Optional date or empty string",
      "items": ["Optional checklist items"]
    }
  ]
}

Rules:
- Use only block types from the catalog.
- Build a practical system for the user request, not a generic template.
- Prefer 3 to 7 phases when the request needs structured workstreams.
- Every task-like block must be concrete and actionable.
- Use contact_role for roles to identify, not for fictional personal data.
- Use decision and risk blocks for governance context.
- Keep titles concise.
- Do not invent legal, medical, financial, or administrative facts beyond the user's context.

Block catalog:
{$catalog}

User request:
{$request}
PROMPT;
    }

    /**
     * @return array<string,mixed>
     */
    private function extractJson(string $content): array
    {
        $content = trim($content);
        if ($content === '') {
            throw new InvalidArgumentException('The AI returned an empty blueprint.');
        }

        try {
            $decoded = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (\JsonException) {
        }

        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        if ($start === false || $end === false || $end <= $start) {
            throw new InvalidArgumentException('The AI did not return valid JSON.');
        }

        try {
            $decoded = json_decode(substr($content, $start, $end - $start + 1), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $th) {
            throw new InvalidArgumentException('The AI returned invalid JSON.', previous: $th);
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('The AI returned an invalid blueprint payload.');
        }

        return $decoded;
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
