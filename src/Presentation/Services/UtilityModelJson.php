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
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A JSON answer from the workspace's utility model, billed to the workspace: how a workflow is drawn from a
 * sentence (ProcessDrafts). Kept from the AI creation of client folders, removed with lot 1 of « Projets » (18/11).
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
        $model = $this->writerModel();
        $this->assertCanGenerate($workspace, $model);

        $service = $this->factory->create(CompletionServiceInterface::class, $model);
        $generator = $service->generateCompletion($model, [
            'prompt' => $prompt,
            'temperature' => 0.2,
        ]);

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
        if (!$cost instanceof CreditCount) {
            $cost = new CreditCount(0);
        }

        // Sous le verrou de l'espace : deux débits simultanés ne s'écrasent plus (C2-31).
        $debit = fn () => $workspace->deductCredit($cost, $this->negativeBalance);
        $this->ledger === null ? $debit() : $this->ledger->apply($workspace, $debit);
        $this->events->dispatch(new CreditUsageEvent($workspace, $cost));
        $this->em->flush();

        return $this->extractJson($text);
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
