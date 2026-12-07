<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Kie\Text;

use Ai\Domain\Completion\MessageServiceInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Custom\MessageService as OpenRouter;
use Billing\Domain\Exceptions\UsageLimitException;
use Generator;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;
use Traversable;

/**
 * kie.ai first for the OpenRouter models it also serves, OpenRouter behind it
 * (06/12, decision of Yves). A turn kie.ai refuses or drops before its first
 * word goes to OpenRouter whole, and the user sees one answer. Once a word is
 * out, a failure stays a failure: restarting elsewhere would repeat the text
 * and the tools already run.
 */
class MessageService implements MessageServiceInterface
{
    public function __construct(
        private TextTransport $kie,
        private OpenRouter $openRouter,
        private ClaudeMessageService $claude,
        private GptMessageService $gpt,
        private GrokMessageService $grok,
        private ?LoggerInterface $logger = null,
    ) {
    }

    #[Override]
    public function supportsModel(Model $model): bool
    {
        return $this->kie->isConfigured()
            && TextModels::find($model->value) !== null
            && $this->openRouter->supportsModel($model);
    }

    /** Listed under OpenRouter: this only changes the road a turn takes. */
    #[Override]
    public function getSupportedModels(): Traversable
    {
        yield from [];
    }

    #[Override]
    public function generateMessage(Model $model, MessageEntity $message, ?array $params = null): Generator
    {
        $service = match (TextModels::find($model->value)['api'] ?? null) {
            'anthropic' => $this->claude,
            'openai' => $this->gpt,
            'xai' => $this->grok,
            default => null,
        };

        if ($service !== null) {
            $started = false;
            try {
                $turn = $service->generateMessage($model, $message, $params);
                foreach ($turn as $key => $part) {
                    $started = true;
                    yield $key => $part;
                }

                return $turn->getReturn();
            } catch (GenerationCancelledException | InsufficientCreditsException | UsageLimitException $e) {
                throw $e; // The user's or the plan's decision, not kie.ai's failure.
            } catch (Throwable $e) {
                if ($started) {
                    throw $e;
                }
                $this->logger?->warning('kie.ai did not answer, OpenRouter takes the turn', [
                    'model' => $model->value,
                    'error' => mb_substr($e->getMessage(), 0, 200),
                ]);
            }
        }

        return yield from $this->openRouter->generateMessage($model, $message, $params);
    }
}
