<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Ollama;

use Ai\Domain\Embedding\EmbeddingResponse;
use Ai\Domain\Embedding\EmbeddingServiceInterface;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Traversable;

class EmbeddingService implements EmbeddingServiceInterface
{
    private const CHUNK_OVERLAP = 200; // Characters to overlap between chunks
    private const MAX_CHUNK_SIZE = 1000; // Maximum characters per chunk
    private const MAX_TOKENS_PER_BATCH = 7000; // Stay under 8192 token limit with buffer
    private const CHARS_PER_TOKEN = 4; // Conservative estimate (non-English can be 1-2 chars/token)

    private array $models = [];

    public function __construct(
        private ModelRegistry $registry,
        private Client $client,
        private CostCalculator $calc
    ) {
        // Find the Ollama provider in the directory array
        foreach ($this->registry['directory'] as $provider) {
            if (($provider['key'] ?? null) === 'ollama') {
                foreach ($provider['models'] ?? [] as $model) {
                    if ($model['type'] === 'embedding') {
                        $this->models[] = trim($model['key']);
                    }
                }

                break;
            }
        }
    }

    #[Override]
    public function supportsModel(Model $model): bool
    {
        return in_array($model->value, $this->models);
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        foreach ($this->models as $model) {
            yield new Model($model);
        }
    }

    #[Override]
    public function generateEmbedding(Model $model, string $text): EmbeddingResponse
    {
        // If text is not valid UTF-8, attempt to fix it by transliterating where possible
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = iconv('UTF-8', 'UTF-8//TRANSLIT//IGNORE', $text);
        }

        $chunks = $this->createOverlappingChunks($text);
        $tokens = 0;
        $maps = [];

        // Process chunks in batches based on estimated token count
        $groups = $this->batchChunksByTokenLimit($chunks);

        foreach ($groups as $group) {
            if (!$group) {
                continue;
            }

            try {
                $resp = $this->client->sendRequest('POST', '/v1/embeddings', [
                    'model' => preg_replace('/^ollama\//', '', trim($model->value)),
                    'input' => $group,
                ]);
            } catch (ClientExceptionInterface $th) {
                throw new ApiException($th->getMessage(), previous: $th);
            }

            $json = json_decode($resp->getBody()->getContents());

            if ($resp->getStatusCode() !== 200) {
                throw new ApiException($json->error->message);
            }

            foreach ($json->data as $data) {
                $maps[] = new EmbeddingMap(
                    $group[$data->index],
                    $data->embedding
                );
            }

            $tokens += $json->usage->total_tokens;
        }

        $cost = $this->calc->calculate($tokens, $model);

        return new EmbeddingResponse(
            new Embedding(...$maps),
            $cost
        );
    }

    private function createOverlappingChunks(string $text): array
    {
        $chunks = [];
        $paragraphs = $this->splitIntoParagraphs($text);
        $currentChunk = '';

        foreach ($paragraphs as $paragraph) {
            // Check if adding this paragraph would exceed chunk size
            if (mb_strlen($currentChunk . "\n" . $paragraph) > self::MAX_CHUNK_SIZE) {
                $chunks[] = trim($currentChunk);
                // Start new chunk with overlap from previous chunk
                $currentChunk = $this->getOverlap($currentChunk) . $paragraph;
            } else {
                $currentChunk .= ($currentChunk === '' ? '' : "\n") . $paragraph;
            }
        }

        // Add the last chunk if not empty
        if (trim($currentChunk) !== '') {
            $chunks[] = trim($currentChunk);
        }

        return $chunks;
    }

    private function splitIntoParagraphs(string $text): array
    {
        $result = [];

        // Split on single newlines
        $paragraphs = explode("\n", $text);

        // Process each line
        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }

            // If a single line is too long, split it by words
            if (mb_strlen($paragraph) > self::MAX_CHUNK_SIZE) {
                $words = explode(' ', $paragraph);
                $tempLine = '';

                foreach ($words as $word) {
                    // Handle oversized "words" (e.g., Chinese text, minified code, base64)
                    // by splitting at character boundaries
                    while (mb_strlen($word) > self::MAX_CHUNK_SIZE) {
                        if ($tempLine !== '') {
                            $result[] = trim($tempLine);
                            $tempLine = '';
                        }
                        $result[] = mb_substr($word, 0, self::MAX_CHUNK_SIZE);
                        $word = mb_substr($word, self::MAX_CHUNK_SIZE);
                    }

                    if (mb_strlen($tempLine . ' ' . $word) > self::MAX_CHUNK_SIZE) {
                        if ($tempLine !== '') {
                            $result[] = trim($tempLine);
                        }
                        $tempLine = $word;
                    } else {
                        $tempLine .= ($tempLine === '' ? '' : ' ') . $word;
                    }
                }

                if ($tempLine !== '') {
                    $result[] = trim($tempLine);
                }
            } else {
                $result[] = $paragraph;
            }
        }

        return $result;
    }

    private function getOverlap(string $text): string
    {
        // Get the last N characters of text, breaking at word boundaries
        $words = explode(' ', $text);
        $overlap = '';

        for ($i = count($words) - 1; $i >= 0; $i--) {
            $temp = $words[$i] . ' ' . $overlap;
            if (mb_strlen($temp) > self::CHUNK_OVERLAP) {
                break;
            }
            $overlap = $temp;
        }

        return trim($overlap) . "\n";
    }

    /**
     * Batch chunks based on estimated token count to stay within API limits
     */
    private function batchChunksByTokenLimit(array $chunks): array
    {
        $groups = [];
        $currentGroup = [];
        $currentChars = 0;
        $maxCharsPerBatch = self::MAX_TOKENS_PER_BATCH * self::CHARS_PER_TOKEN;

        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }

            $chunkChars = mb_strlen($chunk);

            // If this single chunk exceeds the limit, send it alone
            if ($chunkChars > $maxCharsPerBatch) {
                if (!empty($currentGroup)) {
                    $groups[] = $currentGroup;
                    $currentGroup = [];
                    $currentChars = 0;
                }
                $groups[] = [$chunk];
                continue;
            }

            // Check if adding this chunk would exceed the batch limit
            if ($currentChars + $chunkChars > $maxCharsPerBatch) {
                $groups[] = $currentGroup;
                $currentGroup = [$chunk];
                $currentChars = $chunkChars;
            } else {
                $currentGroup[] = $chunk;
                $currentChars += $chunkChars;
            }
        }

        if (!empty($currentGroup)) {
            $groups[] = $currentGroup;
        }

        return $groups;
    }
}
