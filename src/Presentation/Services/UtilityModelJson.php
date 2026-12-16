<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Domain\ValueObjects\Token;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A JSON answer from the workspace's utility model, billed to the workspace: how a workflow is drawn from a
 * sentence (ProcessDrafts), and how a new project is prepared, at a price said before (ProjectPreparation, lot 9 of
 * « Projets »).
 */
final class UtilityModelJson
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private EventDispatcherInterface $events,
        private EntityManagerInterface $em,

        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        #[Inject('option.features.titler.model')]
        private ?string $utilityModel = null,
        private ?\Billing\Domain\Services\WorkspaceCreditLedger $ledger = null,
        private ?CostCalculator $costs = null,
    ) {
    }

    /**
     * The workspace's utility model answers $prompt with a JSON object, its cost taken from
     * the workspace's credits.
     *
     * @return array<string,mixed>
     */
    public function json(WorkspaceEntity $workspace, string $prompt): array
    {
        [$text, $cost] = $this->complete($workspace, $prompt);
        $this->debit($workspace, $cost);

        return $this->extractJson($text);
    }

    /**
     * A JSON answer sold at a price said before (lot 9 of « Projets »): nothing is debited here, the caller debits
     * that price with `debit()` once the answer is used, so an answer that cannot be used costs nothing.
     *
     * @return array<string,mixed>
     */
    public function quote(WorkspaceEntity $workspace, string $prompt, int $maxTokens): array
    {
        [$text] = $this->complete($workspace, $prompt, $maxTokens);

        return $this->extractJson($text);
    }

    /**
     * What an answer of at most $outputTokens to a prompt of at most $inputTokens costs at most, in whole credits;
     * null when the workspace may not use the model.
     */
    public function price(WorkspaceEntity $workspace, int $inputTokens, int $outputTokens): ?CreditCount
    {
        $model = $this->writerModel();
        if ($this->costs === null || !$workspace->isModelGranted($model)) {
            return null;
        }

        $most = (float) ($this->costs->calculate($inputTokens, $model, CostCalculator::INPUT)->value ?? 0)
            + (float) ($this->costs->calculate($outputTokens, $model, CostCalculator::OUTPUT)->value ?? 0);

        return new CreditCount(max(1, (int) ceil($most)));
    }

    public function debit(WorkspaceEntity $workspace, CreditCount $cost): void
    {
        // Sous le verrou de l'espace : deux débits simultanés ne s'écrasent plus (C2-31).
        $debit = fn () => $workspace->deductCredit($cost, $this->negativeBalance);
        $this->ledger === null ? $debit() : $this->ledger->apply($workspace, $debit);
        $this->events->dispatch(new CreditUsageEvent($workspace, $cost));
        $this->em->flush();
    }

    public function model(): Model
    {
        return $this->writerModel();
    }

    /** @return array{0: string, 1: CreditCount} the answer and what it cost */
    private function complete(WorkspaceEntity $workspace, string $prompt, ?int $maxTokens = null): array
    {
        $model = $this->writerModel();
        $this->assertCanGenerate($workspace, $model);

        $service = $this->factory->create(CompletionServiceInterface::class, $model);
        $generator = $service->generateCompletion($model, array_filter([
            'prompt' => $prompt,
            'temperature' => 0.2,
            'max_tokens' => $maxTokens,
        ], fn ($value) => $value !== null));

        // Services now stream text parts and a usage part; older ones still
        // yield chunks of tokens.
        $text = '';
        $streamed = null;
        foreach ($generator as $chunk) {
            if ($chunk instanceof TextDeltaPart) {
                $text .= $chunk->delta;
            } elseif ($chunk instanceof UsagePart) {
                $streamed = $chunk->cost;
            } elseif ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                $text .= (string) $chunk->data;
            }
        }

        $cost = $streamed ?? $generator->getReturn();

        return [$text, $cost instanceof CreditCount ? $cost : new CreditCount(0)];
    }

    private function writerModel(): Model
    {
        return new Model($this->utilityModel ?: 'openrouter/openai/gpt-6-luna');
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
     * @return array<string,mixed>
     */
    private function extractJson(string $content): array
    {
        $content = trim($content);
        if ($content === '') {
            throw new InvalidArgumentException('The AI returned an empty answer.');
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
            throw new InvalidArgumentException('The AI did not return a JSON object.');
        }

        return $decoded;
    }
}
