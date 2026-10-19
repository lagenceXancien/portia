<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

final readonly class NormalizedWatchContent
{
    /**
     * Below this a page carries nothing a claim could rest on: a bot wall, a
     * 404, a paywall teaser, a video page, a JavaScript shell.
     *
     * Measured, not guessed — on a real corpus the unusable pages came in at
     * 35, 74, 114 and 210 words while the thinnest genuine article held 754,
     * against a median of 3188.
     */
    private const MIN_SUBSTANTIAL_WORDS = 250;

    public function __construct(
        public string $text,
        public string $contentHash,
        public string $excerpt,
        public int $wordCount,
    ) {
    }

    /**
     * Substance is the test, not vocabulary. Matching on "bot", "robot" or
     * "captcha" would discard real articles on a watch about artificial
     * intelligence, and would still miss every block page written in a
     * language nobody thought to list.
     */
    public function substantiatesAClaim(): bool
    {
        return $this->wordCount >= self::MIN_SUBSTANTIAL_WORDS;
    }
}
