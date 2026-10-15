<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Domain\ValueObjects\HeaderParams;

/**
 * Mirrors request values into HTTP headers, as the modern Streamable HTTP
 * transport requires: the tool name into Mcp-Name, and each argument a tool
 * annotated with x-mcp-header into Mcp-Param-{name}.
 *
 * A value that cannot travel as a plain header -- anything outside visible
 * ASCII, a control character, leading or trailing whitespace -- is sent as
 * =?base64?...?= instead. So is a value that merely looks like that form,
 * or the server would decode it into something the body does not contain.
 * Getting this wrong makes the server refuse the call as a header mismatch.
 */
final class HeaderEncoder
{
    private const SENTINEL_PREFIX = '=?base64?';
    private const SENTINEL_SUFFIX = '?=';

    /** Integers beyond this cannot be represented exactly in JavaScript. */
    private const MAX_SAFE_INTEGER = 9007199254740991;

    public static function encode(string $value): string
    {
        $plain = !preg_match('/[^\x20-\x7e\t]/', $value)
            && trim($value, " \t") === $value
            && !(
                str_starts_with($value, self::SENTINEL_PREFIX)
                && str_ends_with($value, self::SENTINEL_SUFFIX)
            );

        return $plain
            ? $value
            : self::SENTINEL_PREFIX . base64_encode($value) . self::SENTINEL_SUFFIX;
    }

    /**
     * The Mcp-Param-* headers for a call.
     *
     * An argument that is absent or null gets no header, as the protocol
     * specifies. So does one whose type an annotation may not carry -- the
     * server would reject the call either way, and leaving the header out
     * keeps the rejection about the argument rather than the encoding.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,string>
     */
    public static function paramHeaders(array $arguments, HeaderParams $params): array
    {
        $headers = [];

        foreach ($params->all() as $param) {
            $value = $arguments;

            foreach ($param['path'] as $segment) {
                if (!is_array($value) || !array_key_exists($segment, $value)) {
                    continue 2;
                }

                $value = $value[$segment];
            }

            $string = self::stringify($value);

            if ($string !== null) {
                $headers['Mcp-Param-' . $param['header']] = self::encode($string);
            }
        }

        return $headers;
    }

    private static function stringify(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) && abs($value) <= self::MAX_SAFE_INTEGER => (string) $value,
            // JSON has one number type: a whole number the model wrote as 42.0
            // arrives as a float, and still names an integer.
            is_float($value)
                && is_finite($value)
                && floor($value) === $value
                && abs($value) <= self::MAX_SAFE_INTEGER => (string) (int) $value,
            default => null,
        };
    }
}
