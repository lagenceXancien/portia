<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie\Text;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Anthropic\MessageHistoryBuilder;
use Ai\Infrastructure\Services\Anthropic\MessageService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Infrastructure\Services\PromptCacheTokenCalculator;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Easy\Container\Attributes\Inject;
use Override;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * Our Anthropic service run against kie.ai, for an OpenRouter Claude model:
 * billed at that model's rates, set up from the direct Claude card.
 */
class ClaudeMessageService extends MessageService
{
    public function __construct(
        ClaudeClient $client,
        CostCalculator $calc,
        MessageHistoryBuilder $history,
        ToolCollection $tools,
        PersonalizationBuilder $personalization,
        ModelRegistry $registry,
        #[Inject('option.features.chat.max_tool_rounds')]
        int $maxToolRounds = 8,
        ?LoggerInterface $logger = null,
        ?PromptCacheTokenCalculator $cacheTokens = null,
    ) {
        parent::__construct($client, $calc, $history, $tools, $personalization, $registry, $maxToolRounds, $logger, $cacheTokens);
    }

    #[Override]
    protected function getModelConfig(Model $model): ?array
    {
        $card = TextModels::find($model->value)['card'] ?? null;

        return $card === null ? null : parent::getModelConfig(new Model($card));
    }
}
