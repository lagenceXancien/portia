<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Utils;

use Ai\Domain\ValueObjects\Content;

class TextProcessor
{
    /**
     * List of common special characters and control characters to remove
     */
    private static array $specialChars = [
        '\x00-\x1F', // Control characters
        '\x7F',      // DEL character
        '[\xA0]',    // Non-breaking space
        '[^\S\r\n]+', // Multiple spaces/tabs (but keep single newlines)
    ];

    /**
     * Sanitize the content by taking the first $maxWords words
     *
     * @param Content $content The content to sanitize
     * @param int $maxWords The maximum number of words to take
     * @return string The sanitized content
     */
    public static function sanitize(
        Content $content,
        int $maxWords = 100
    ): string {
        $text = $content->value;

        // Remove special characters and normalize spaces
        $pattern = '/(' . implode('|', self::$specialChars) . ')/u';
        $text = preg_replace($pattern, ' ', $text);

        // Remove multiple consecutive spaces/newlines
        $text = preg_replace('/\s+/', ' ', $text);

        // Remove URLs
        $text = preg_replace('/https?:\/\/\S+/', '', $text);

        // Remove email addresses
        $text = preg_replace('/[\w\-\.]+@([\w\-]+\.)+[\w\-]{2,4}/', '', $text);

        // Split into words using Unicode word boundaries
        $words = preg_split('/\b/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        // Trim first, and keep the trimmed value. Splitting on \b yields the
        // separators between words as tokens of their own; they have to be
        // dropped here rather than merely tested, or they survive into the
        // output as extra spaces and, worse, count against $maxWords -- which
        // silently halved the content every caller thought it was sending.
        $words = array_map('trim', $words);

        // Filter out meaningless words
        $words = array_filter($words, function ($word) {
            if ($word === '') {
                return false;
            }

            // Remove standalone numbers
            if (is_numeric($word)) {
                return false;
            }

            // Drop single characters that are not letters -- those are the
            // fragments \b splitting leaves behind ("don't" -> "don", "'",
            // "t"). A single *letter* is kept, because it is a real word in
            // plenty of languages: Russian "в"/"и", Italian "e"/"o", French
            // "a"/"y". The rule used to allow only English "a" and "i", and
            // only ever spared other alphabets because strlen counts bytes.
            if (mb_strlen($word) === 1 && !preg_match('/^\p{L}$/u', $word)) {
                return false;
            }

            // Remove if it's just punctuation
            return !preg_match('/^[\p{P}\s]+$/u', $word);
        });

        // Take only the specified number of words
        $limitedWords = array_slice(array_values($words), 0, $maxWords);

        // Join the words back together
        return trim(implode(' ', $limitedWords));
    }

    /**
     * Get the system message for the title generator
     *
     * Language is deliberately the first step rather than one bullet among
     * many: everything around the content -- this prompt, the wrapper in
     * getUserMessage() -- is English, and against a short non-English input
     * that scaffold is enough to pull the answer into English.
     *
     * @param null|string $fallbackLanguage Human-readable language name to use
     *                                      only when the content is too short
     *                                      to identify a language from.
     * @return string The system message
     */
    public static function getSystemMessage(
        ?string $fallbackLanguage = null
    ): string {
        $fallback = $fallbackLanguage
            ? "If, and only if, the content is too short to identify a language"
            . " from, write the title in {$fallbackLanguage}."
            : "If the content is too short to identify a language from, use the"
            . " language it most resembles.";

        return <<<PROMPT
You are a precise title generator.

Step 1. Identify the language the content is written in. {$fallback}
Step 2. Write a single title in THAT language. Never translate the title into
English, and never answer in English unless the content itself is English.

Requirements for the title:
- Length: 30-64 characters
- Style: Natural language, not a list
- Format: Blog post/news article style
- No quotes, special characters, or emojis
- Proper capitalization for the language you identified
- Single title only, no variations

Respond ONLY with the generated title, no explanations, no language name, and
no additional text.
PROMPT;
    }

    /**
     * Get the user message for the title generator
     *
     * @param string $content The content to generate the title for
     * @return string The user message
     */
    public static function getUserMessage(string $content): string
    {
        return <<<USER
Content to generate title for:
"""{$content}"""
USER;
    }
}
