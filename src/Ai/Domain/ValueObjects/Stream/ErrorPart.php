<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class ErrorPart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $message,
        public readonly ?string $code = null,
        public readonly ?bool $retryable = null,
        public readonly ?string $reference = null,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'error';
    }

    #[Override]
    protected function serializePayload(): array
    {
        $payload = ['message' => $this->message];

        // The browser reads these off the top level of the event data. Passing
        // them through `withAttribute()` nested them under `attributes`, where
        // the chat never looked — every failure arrived unclassified and with
        // its retry hint dropped, whatever the handler had determined.
        if ($this->code !== null) {
            $payload['code'] = $this->code;
        }

        if ($this->retryable !== null) {
            $payload['retryable'] = $this->retryable;
        }

        if ($this->reference !== null) {
            $payload['reference'] = $this->reference;
        }

        return $payload;
    }
}
