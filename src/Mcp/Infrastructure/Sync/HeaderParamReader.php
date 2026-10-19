<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync;

use Mcp\Domain\ValueObjects\HeaderParams;
use Mcp\Infrastructure\Sync\Exceptions\InvalidToolException;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Finds the arguments a tool wants mirrored into request headers -- the
 * "x-mcp-header" annotation of the Streamable HTTP transport -- and checks
 * each against the specification's rules.
 *
 * The rules are strict and so is this: a client MUST NOT offer a tool whose
 * annotation breaks any of them. Read from the schema as the server sent
 * it, before sanitising, because an annotation in a place the rules forbid
 * -- inside a definition reached by reference, an array's items, a
 * composition -- is itself what makes the tool invalid.
 */
final class HeaderParamReader
{
    private const MAX_DEPTH = 64;

    /** An HTTP field-name token (RFC 9110 section 5.6.2). */
    private const TOKEN = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/';

    /** Keywords whose value is data, where the key may appear innocently. */
    private const DATA = ['enum', 'const', 'default', 'examples'];

    /** Types whose values can be sent in a header. "number" is not one. */
    private const PRIMITIVES = ['string', 'integer', 'boolean'];

    /**
     * @param array<array-key,mixed>|null $schema
     * @throws InvalidToolException
     */
    public function read(?array $schema): HeaderParams
    {
        if ($schema === null) {
            return new HeaderParams();
        }

        $found = [];
        $this->walk($schema, [], 0, $found);

        $seen = [];

        foreach ($found as $param) {
            $name = strtolower($param['header']);

            if (isset($seen[$name])) {
                throw new InvalidToolException(sprintf(
                    'Two of the tool\'s parameters claim the same "%s" header.',
                    $param['header']
                ));
            }

            $seen[$name] = true;
        }

        try {
            return new HeaderParams($found);
        } catch (InvalidValueException $e) {
            throw new InvalidToolException('The tool\'s header parameters are malformed.', 0, $e);
        }
    }

    /**
     * @param list<string>|null $path The chain of "properties" keys leading
     *  here, or null once that chain is broken.
     * @param list<array{path:list<string>,header:string}> $found
     * @throws InvalidToolException
     */
    private function walk(mixed $node, ?array $path, int $depth, array &$found): void
    {
        if (!is_array($node)) {
            return;
        }

        if ($depth > self::MAX_DEPTH) {
            throw new InvalidToolException('The tool\'s input schema is nested too deeply.');
        }

        if (!array_is_list($node) && array_key_exists('x-mcp-header', $node)) {
            $found[] = $this->param($node, $path);
        }

        foreach ($node as $key => $value) {
            if (in_array($key, self::DATA, true)) {
                continue;
            }

            if ($key === 'properties' && is_array($value) && !array_is_list($value)) {
                foreach ($value as $property => $sub) {
                    $this->walk($sub, $path === null ? null : [...$path, (string) $property], $depth + 1, $found);
                }

                continue;
            }

            // Anything reached other than through "properties" -- items,
            // oneOf, $defs and the rest -- cannot be mirrored.
            $this->walk($value, null, $depth + 1, $found);
        }
    }

    /**
     * @param array<array-key,mixed> $node
     * @param list<string>|null $path
     * @return array{path:list<string>,header:string}
     * @throws InvalidToolException
     */
    private function param(array $node, ?array $path): array
    {
        $header = $node['x-mcp-header'];

        if ($path === null || $path === []) {
            throw new InvalidToolException(
                'The tool asks for a header from a parameter that cannot be read directly.'
            );
        }

        if (!is_string($header) || preg_match(self::TOKEN, $header) !== 1) {
            throw new InvalidToolException('The tool asks for a header with an invalid name.');
        }

        if (!in_array($node['type'] ?? null, self::PRIMITIVES, true)) {
            throw new InvalidToolException(sprintf(
                'The tool asks for its "%s" header from a parameter that is not a string, integer or boolean.',
                $header
            ));
        }

        return ['path' => $path, 'header' => $header];
    }
}
