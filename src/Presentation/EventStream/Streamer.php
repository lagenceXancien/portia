<?php

declare(strict_types=1);

namespace Presentation\EventStream;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\GenerationCancelledException;
use Ai\Domain\ValueObjects\Call;
use Ai\Domain\ValueObjects\CallResult;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\GenerationPhase;
use Ai\Domain\ValueObjects\ReasoningToken;
use Ai\Domain\ValueObjects\Token;
use Ai\Domain\ValueObjects\Stream\StreamPartInterface;
use Billing\Domain\Exceptions\UsageLimitException;
use Generator;
use JsonSerializable;
use Presentation\Resources\Api\MessageResource;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

class Streamer
{
    /** @var list<string> */
    private const STREAMABLE_TYPES = [
        'text-delta',
        'reasoning-delta',
        'reasoning-section-start',
        'tool-call',
        'tool-result',
        'source',
        'library-item',
        'error',
        'usage',
        'finish',
    ];

    private bool $isOpened = false;

    public function __construct(private ?LoggerInterface $logger = null)
    {
    }

    public function open(): void
    {
        if ($this->isOpened) {
            return;
        }

        $this->isOpened = true;

        while (ob_get_level() > 0) {
            if (!@ob_end_flush()) {
                break;
            }
        }
    }

    public function sendEvent(
        string $event,
        null|string|Stringable|array|JsonSerializable $data = null,
        ?string $id = null,
    ): void {
        $payload = match (true) {
            $data instanceof Stringable => (string) $data,
            default => $data,
        };
        $encoded = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_THROW_ON_ERROR
        );

        echo 'event: ' . str_replace(["\r", "\n"], '', $event) . PHP_EOL;
        foreach (preg_split('/\R/', $encoded) ?: [$encoded] as $line) {
            echo 'data: ' . $line . PHP_EOL;
        }

        echo "id: " . ($id ?: (string) microtime(true)) . PHP_EOL . PHP_EOL;
        flush();
    }

    public function close(): void
    {
        if (!$this->isOpened) {
            return;
        }

        $this->isOpened = false;
    }

    /**
     * @param Generator<int,Chunk|StreamPartInterface|MessageEntity> $generator
     */
    public function stream(Generator $generator): void
    {
        $this->open();
        $terminalSent = false;

        try {
            foreach ($generator as $item) {
                if (connection_aborted()) {
                    try {
                        $generator->throw(new GenerationCancelledException());
                        while ($generator->valid()) {
                            $generator->next();
                        }
                    } catch (Throwable) {
                        // The client is gone; the generation handler still cleaned up.
                    }
                    break;
                }

                if ($item instanceof MessageEntity) {
                    $message = new MessageResource($item, ['conversation']);
                    $this->sendEvent('message', $message);
                    continue;
                }

                if ($item instanceof StreamPartInterface) {
                    if (in_array($item->getType(), self::STREAMABLE_TYPES, true)) {
                        $this->sendEvent($item->getType(), $item);
                        $terminalSent = $terminalSent || $item->getType() === 'finish';
                    }

                    continue;
                }

                $event = match (true) {
                    $item->data instanceof Token => 'token',
                    $item->data instanceof Call => 'call',
                    $item->data instanceof CallResult => 'call-result',
                    $item->data instanceof ReasoningToken => 'reasoning-token',
                    $item->data instanceof GenerationPhase => 'phase',
                    default => 'ping',
                };

                $this->sendEvent($event, $item);
            }
        } catch (InsufficientCreditsException | UsageLimitException $th) {
            $this->logger?->notice('Chat generation was rejected by billing.', [
                'exception' => $th,
            ]);
            if (!$terminalSent) {
                $this->sendEvent('error', [
                    'type' => 'error',
                    'code' => 'billing_rejected',
                    'message' => 'Crédits insuffisants ou limite d’utilisation atteinte.',
                    'retryable' => false,
                ]);
                $this->sendFallbackFinish();
            }
        } catch (Throwable $th) {
            $this->logger?->error('Unexpected chat event-stream failure.', [
                'exception' => $th,
            ]);
            if (!$terminalSent) {
                $this->sendEvent('error', [
                    'type' => 'error',
                    'code' => 'stream_failed',
                    'message' => 'La génération a échoué. Veuillez réessayer.',
                    'retryable' => true,
                ]);
                $this->sendFallbackFinish();
            }
        } finally {
            $this->close();
        }
    }

    private function sendFallbackFinish(): void
    {
        $this->sendEvent('finish', [
            'type' => 'finish',
            'status' => 'failed',
            'run_id' => null,
            'conversation_id' => null,
            'message_id' => null,
            'persisted' => false,
        ]);
    }
}
