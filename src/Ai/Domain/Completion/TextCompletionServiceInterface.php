<?php

declare(strict_types=1);

namespace Ai\Domain\Completion;

use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Model;

/**
 * A single-shot, non-streaming completion: a system instruction plus one user
 * message in, text and its cost out.
 *
 * This is the shape every provider already implements for title generation.
 * Rather than duplicate that HTTP plumbing, the title services implement this
 * interface too and express generateTitle() in terms of it -- AiServiceFactory
 * resolves by `instanceof`, so one registered class serves both interfaces.
 */
interface TextCompletionServiceInterface extends AiServiceInterface
{
    /**
     * @param Model $model The model to complete with
     * @param string $instructions The system instruction
     * @param string $input The user message
     * @param int $maxTokens Upper bound on the generated response
     * @return TextCompletionResponse
     */
    public function complete(
        Model $model,
        string $instructions,
        string $input,
        int $maxTokens = 512,
    ): TextCompletionResponse;
}
