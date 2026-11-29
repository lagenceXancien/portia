<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\ValueObjects\Model;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * Resolves a model's real input token budget from ModelRegistry specs while
 * enforcing an operational cap so 1M-token models still compact cleanly and
 * predictably instead of re-sending unbounded history on every turn.
 */
final class ModelContextBudget
{
    public const DEFAULT_CONTEXT_WINDOW = 128000;
    public const DEFAULT_MAX_OUTPUT_TOKENS = 16384;
    public const DEFAULT_OPERATIONAL_CAP = 120000;
    private const MIN_EFFECTIVE_BUDGET = 4000;
    private const MIN_RECENT_MESSAGES = 4;

    public function __construct(
        private ?ModelRegistry $registry = null,
        #[Inject('option.features.chat.context_budget_cap')]
        private ?int $operationalCap = null,
    ) {
    }

    public function forModel(
        ?Model $model,
        int $reservedSystemTokens = 0,
        ?int $overrideInputBudget = null,
    ): ContextBudget {
        [$contextWindow, $maxOutputTokens] = $this->modelSpecs($model);

        $cap = max(
            self::MIN_EFFECTIVE_BUDGET,
            $this->operationalCap ?? self::DEFAULT_OPERATIONAL_CAP,
        );

        if ($overrideInputBudget !== null) {
            $effective = max(1, $overrideInputBudget);
        } else {
            // Keep room for output and system/tool definitions; never let
            // maxOutputTokens consume the entire window on smaller models.
            $reservedOutput = min($maxOutputTokens, (int) floor($contextWindow * 0.35));
            $available = max(
                self::MIN_EFFECTIVE_BUDGET,
                $contextWindow - $reservedOutput - max(0, $reservedSystemTokens),
            );
            $effective = min($available, $cap);
        }

        $autoThreshold = (int) floor($effective * 0.75);
        $criticalThreshold = (int) floor($effective * 0.80);
        $recentKeep = max(
            min(6000, (int) floor($effective * 0.5)),
            min(24000, (int) floor($effective * 0.25)),
        );

        return new ContextBudget(
            contextWindow: $contextWindow,
            maxOutputTokens: $maxOutputTokens,
            effectiveInputBudget: $effective,
            autoCompactThreshold: $autoThreshold,
            criticalCompactThreshold: $criticalThreshold,
            recentKeepTokens: $recentKeep,
            minRecentMessages: self::MIN_RECENT_MESSAGES,
        );
    }

    /**
     * @return array{0: int, 1: int} [contextWindow, maxOutputTokens]
     */
    private function modelSpecs(?Model $model): array
    {
        if ($model === null || $this->registry === null) {
            return [self::DEFAULT_CONTEXT_WINDOW, self::DEFAULT_MAX_OUTPUT_TOKENS];
        }

        $directory = $this->registry['directory'] ?? null;
        if (!is_array($directory)) {
            return [self::DEFAULT_CONTEXT_WINDOW, self::DEFAULT_MAX_OUTPUT_TOKENS];
        }

        $key = $model->value;
        foreach ($directory as $service) {
            foreach ($service['models'] ?? [] as $entry) {
                if (($entry['key'] ?? null) !== $key) {
                    continue;
                }

                $specs = is_array($entry['specs'] ?? null) ? $entry['specs'] : [];
                $window = isset($specs['context_window']) && is_numeric($specs['context_window'])
                    ? max(4096, (int) $specs['context_window'])
                    : self::DEFAULT_CONTEXT_WINDOW;
                $maxOut = isset($specs['max_output_tokens']) && is_numeric($specs['max_output_tokens'])
                    ? max(1024, (int) $specs['max_output_tokens'])
                    : self::DEFAULT_MAX_OUTPUT_TOKENS;

                return [$window, $maxOut];
            }
        }

        return [self::DEFAULT_CONTEXT_WINDOW, self::DEFAULT_MAX_OUTPUT_TOKENS];
    }
}
