<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Intelligence;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\ValueObjects\CreditCount;
use JsonException;
use Override;
use Watch\Application\Intelligence\WatchPromptCatalog;
use Watch\Domain\Intelligence\WatchRunSummarizerInterface;
use Watch\Domain\Intelligence\WatchRunSummaryResult;

final class AiServiceFactoryWatchRunSummarizer implements WatchRunSummarizerInterface
{
    private const MAX_FOLLOW_UP_LENGTH = 180;

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WatchPromptCatalog $prompts,
    ) {
    }

    #[Override]
    public function summarize(
        array $signals,
        string $topic,
        Model $model,
        string $language = 'fr',
    ): WatchRunSummaryResult {
        $service = $this->factory->create(CompletionServiceInterface::class, $model);
        if (!$service instanceof CompletionServiceInterface) {
            throw new ApiException('The configured AI service cannot summarize a watch run.');
        }

        $generator = $service->generateCompletion($model, [
            'prompt' => $this->prompts->summary($signals, $topic, $language),
            'temperature' => 0.2,
            'max_tokens' => 400,
        ]);

        $json = '';
        $cost = null;
        foreach ($generator as $chunk) {
            if ($chunk instanceof TextDeltaPart) {
                $json .= $chunk->delta;
            } elseif ($chunk instanceof UsagePart) {
                $cost = $chunk->cost;
            } elseif ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                $json .= (string) $chunk->data;
            }
        }
        $cost ??= $generator->getReturn();
        if (!$cost instanceof CreditCount) {
            $cost = new CreditCount(0);
        }

        $payload = $this->parsePayload($json);

        return new WatchRunSummaryResult(
            $payload['summary'],
            $payload['follow_ups'],
            credits: (float) $cost->value,
            promptVersion: WatchPromptCatalog::SUMMARIZE_VERSION,
            schemaVersion: WatchPromptCatalog::SUMMARY_SCHEMA_VERSION,
        );
    }

    public function parse(string $json): string
    {
        return $this->parsePayload($json)['summary'];
    }

    /** @return array{summary:string,follow_ups:list<string>} */
    public function parsePayload(string $json): array
    {
        $json = trim($json);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $json, $match) === 1) {
            $json = trim($match[1]);
        }
        try {
            $payload = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new ApiException('The AI provider returned invalid watch summary JSON.', previous: $error);
        }
        $summary = is_array($payload) ? trim((string) ($payload['summary'] ?? '')) : '';
        if ($summary === '') {
            throw new ApiException('The AI provider returned an empty watch summary.');
        }

        // An over-long question is dropped, never cut: a sentence sliced
        // mid-word reads as a bug, and one question fewer costs nothing.
        $followUps = [];
        foreach (is_array($payload['follow_ups'] ?? null) ? $payload['follow_ups'] : [] as $question) {
            $question = trim((string) $question);
            if ($question !== '' && mb_strlen($question) <= self::MAX_FOLLOW_UP_LENGTH) {
                $followUps[] = $question;
            }
        }

        return [
            'summary' => mb_substr($summary, 0, 900),
            'follow_ups' => array_values(array_slice(array_unique($followUps), 0, 4)),
        ];
    }
}
