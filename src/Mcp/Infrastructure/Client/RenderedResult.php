<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

/**
 * A tool result flattened to the text a model reads.
 */
final class RenderedResult
{
    public function __construct(
        public readonly string $text,
        /**
         * The tool reported that it failed. The text is then its explanation,
         * which is meant for the model: it is how a model learns what went
         * wrong and tries again differently.
         */
        public readonly bool $isError,
    ) {
    }
}
