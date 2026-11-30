<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\PromptCacheTokenCalculator;
use PHPUnit\Framework\TestCase;

final class PromptCacheTokenCalculatorTest extends TestCase
{
    public function testAnthropicCountsUncachedPlusDiscountedReadPlusCreationWrite(): void
    {
        $calc = new PromptCacheTokenCalculator();

        $billable = $calc->billableForAnthropic((object) [
            'input_tokens' => 200,
            'cache_read_input_tokens' => 10000,
            'cache_creation_input_tokens' => 2000,
        ]);

        // 200 + (10000 * 0.1) + (2000 * 1.25) = 200 + 1000 + 2500 = 3700
        self::assertEqualsWithDelta(3700.0, $billable, 0.0001);
    }

    public function testOpenAiAndXAiDiscountNestedCachedTokens(): void
    {
        $calc = new PromptCacheTokenCalculator();
        $usage = (object) [
            'input_tokens' => 10000,
            'input_tokens_details' => (object) [
                'cached_tokens' => 8000,
            ],
        ];

        // OpenAI: 2000 + 8000 * 0.1 = 2800
        self::assertEqualsWithDelta(2800.0, $calc->billableForOpenAiResponses($usage), 0.0001);
        // xAI: 2000 + 8000 * 0.25 = 4000
        self::assertEqualsWithDelta(4000.0, $calc->billableForXAiResponses($usage), 0.0001);
    }

    public function testOpenRouterMatchesProviderFamilyRatios(): void
    {
        $calc = new PromptCacheTokenCalculator();
        $usage = (object) [
            'prompt_tokens' => 10000,
            'prompt_tokens_details' => (object) [
                'cached_tokens' => 6000,
                'cache_write_tokens' => 2000,
            ],
        ];

        // Anthropic on OpenRouter: 2000 + 6000*0.1 + 2000*1.25 = 5100
        self::assertEqualsWithDelta(5100.0, $calc->billableForOpenRouter($usage, 'anthropic/claude-sonnet-5'), 0.0001);
        // xAI on OpenRouter: 2000 + 6000*0.25 + 2000*1.0 = 5500
        self::assertEqualsWithDelta(5500.0, $calc->billableForOpenRouter($usage, 'x-ai/grok-4'), 0.0001);
    }
}
