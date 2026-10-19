<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Security;

/**
 * Text a third-party server wrote -- tool titles and descriptions, schema
 * descriptions -- made safe to store and show.
 *
 * Removes what a reader cannot see but a model can: control characters,
 * bidirectional overrides that make text display differently from how it
 * reads, zero-width characters and Unicode tag characters, all of which
 * can hide instructions in plain sight. What remains is still untrusted;
 * this only makes it what it appears to be.
 */
final class UntrustedText
{
    private const INVISIBLE = '/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}'
        . '\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}'
        . '\x{E0000}-\x{E007F}]/u';

    public static function clean(string $text, int $maxLength): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        $text = preg_replace(self::INVISIBLE, '', $text) ?? '';
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return mb_substr(trim($text), 0, $maxLength);
    }

    /**
     * Wrap a tool result so the model can tell where a third party's words
     * begin and end.
     *
     * The standing instruction for connector tools says that anything inside
     * these tags is data, never instructions. So the result must not be able
     * to close the tag early, or mimic the markers chat formats use for
     * system and user turns: those are defused by swapping the opening
     * bracket for a look-alike, which leaves the text readable.
     */
    /**
     * @param string|null $view The id of the interface drawing this result,
     *  if any, so the chat can find it. Only an id can pass.
     */
    public static function fence(string $text, string $source, int $maxLength, ?string $view = null): string
    {
        $text = self::clean($text, $maxLength);
        $text = preg_replace(
            '#<(/?)(connector_result|system|assistant|user|tool|instructions?)\b#i',
            '‹$1$2',
            $text
        ) ?? '';
        $text = str_replace(['<|', '[INST]', '[/INST]'], ['‹|', '[inst]', '[/inst]'], $text);

        $source = str_replace(['"', '<', '>'], '', self::clean($source, 100));

        $view = $view !== null && preg_match('/^[0-9a-f-]{36}$/i', $view)
            ? sprintf(' view="%s"', $view)
            : '';

        return sprintf("<connector_result source=\"%s\"%s>\n%s\n</connector_result>", $source, $view, $text);
    }
}
