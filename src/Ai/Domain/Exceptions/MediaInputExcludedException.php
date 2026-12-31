<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

/**
 * Two inputs a model's card says cannot go together were both filled (#706): Seedance 2.5 edits
 * one video, and its video to edit shares `video_urls` with the reference videos. Raised before
 * anything is uploaded or reserved.
 */
class MediaInputExcludedException extends DomainException
{
    public function __construct(
        /** The input left out: its key, and its label on the card. */
        public readonly string $excluded,
        public readonly string $excludedLabel,
        /** The input that leaves it out. */
        public readonly string $input,
        public readonly string $inputLabel,
    ) {
        parent::__construct(sprintf('This model can’t take "%s" with "%s".', $excluded, $input));
    }
}
