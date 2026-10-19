<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync;

use Mcp\Infrastructure\Security\UntrustedText;
use Mcp\Infrastructure\Sync\Exceptions\InvalidToolException;

/**
 * Turns a server's JSON Schema into one every LLM provider will accept.
 *
 * Tool schemas are JSON Schema 2020-12 and may legitimately use local
 * references, composition and conditionals. The six providers each accept
 * a different subset, and all of them receive the schema verbatim -- so it
 * is rebuilt from known keywords only:
 *
 * - local references ("#/$defs/...") are resolved in place, since not every
 *   provider follows them; a reference to anything outside the document is
 *   refused, as the MCP specification requires, never fetched
 * - unknown keywords and every "x-" extension are dropped
 * - titles and descriptions are cleaned of invisible characters
 * - depth, size and property counts are capped, because a schema is also a
 *   way to spend someone else's context window
 *
 * A schema that cannot be made usable makes its tool unavailable -- one
 * tool, never the whole server.
 */
final class SchemaSanitiser
{
    private const MAX_DEPTH = 16;
    private const MAX_NODES = 2000;
    private const MAX_PROPERTIES = 128;
    private const MAX_REF_DEPTH = 8;
    private const MAX_TEXT = 1024;

    /** Serialised size of an input schema, after sanitising. */
    public const MAX_BYTES = 32 * 1024;

    /** Keywords whose value is one subschema. */
    private const SCHEMA = [
        'items', 'additionalItems', 'additionalProperties', 'contains', 'propertyNames',
        'unevaluatedItems', 'unevaluatedProperties', 'not', 'if', 'then', 'else',
    ];

    /** Keywords whose value is a list of subschemas. */
    private const SCHEMA_LIST = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

    /** Keywords whose value maps names to subschemas. */
    private const SCHEMA_MAP = ['properties', 'patternProperties', 'dependentSchemas'];

    /** Keywords whose value is data, kept as it is. */
    private const VALUES = [
        'type', 'required', 'enum', 'const', 'default', 'examples', 'format', 'pattern',
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
        'minLength', 'maxLength', 'minItems', 'maxItems', 'uniqueItems',
        'minProperties', 'maxProperties', 'minContains', 'maxContains', 'dependentRequired',
        'nullable', 'readOnly', 'writeOnly', 'deprecated', 'contentMediaType', 'contentEncoding',
    ];

    private const TEXT = ['title', 'description'];

    /** Stands in for an empty schema, which would serialise as a JSON list. */
    private const ANY = ['description' => 'Any value.'];

    private int $nodes = 0;

    /** @var array<array-key,mixed> */
    private array $root = [];

    /**
     * A tool's input schema: always an object schema.
     *
     * @return array<string,mixed>
     * @throws InvalidToolException
     */
    public function input(mixed $schema): array
    {
        if ($schema === null) {
            // Older servers sometimes leave it out for tools that take nothing.
            return ['type' => 'object'];
        }

        if (!is_array($schema) || ($schema !== [] && array_is_list($schema))) {
            throw new InvalidToolException('The tool\'s input schema is malformed.');
        }

        if (isset($schema['type']) && $schema['type'] !== 'object') {
            throw new InvalidToolException('The tool\'s input schema does not describe an object.');
        }

        $clean = $this->run($schema);
        $clean = is_array($clean) ? $clean : [];
        $clean['type'] = 'object';

        $size = strlen((string) json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        if ($size > self::MAX_BYTES) {
            throw new InvalidToolException(sprintf(
                'The tool\'s input schema is too large (%d KB; the limit is %d KB).',
                (int) ceil($size / 1024),
                self::MAX_BYTES / 1024
            ));
        }

        return $clean;
    }

    /**
     * A tool's output schema, which only describes results. One that cannot
     * be used is dropped rather than failing the tool.
     *
     * @return array<string,mixed>|null
     */
    public function output(mixed $schema): ?array
    {
        if (!is_array($schema) || $schema === [] || array_is_list($schema)) {
            return null;
        }

        try {
            $clean = $this->run($schema);
        } catch (InvalidToolException) {
            return null;
        }

        return is_array($clean) && strlen((string) json_encode($clean)) <= self::MAX_BYTES
            ? $clean
            : null;
    }

    /**
     * @param array<array-key,mixed> $schema
     * @return array<string,mixed>|bool
     * @throws InvalidToolException
     */
    private function run(array $schema): array|bool
    {
        $this->nodes = 0;
        $this->root = $schema;

        return $this->node($schema, 0, []);
    }

    /**
     * @param list<string> $refs References being resolved on the way here,
     *  to stop a recursive definition from expanding forever.
     * @return array<string,mixed>|bool
     * @throws InvalidToolException
     */
    private function node(mixed $node, int $depth, array $refs): array|bool
    {
        if (is_bool($node)) {
            return $node;
        }

        if (!is_array($node) || ($node !== [] && array_is_list($node))) {
            throw new InvalidToolException('The tool\'s input schema is malformed.');
        }

        if ($depth > self::MAX_DEPTH) {
            throw new InvalidToolException('The tool\'s input schema is nested too deeply.');
        }

        if (++$this->nodes > self::MAX_NODES) {
            throw new InvalidToolException('The tool\'s input schema is too large.');
        }

        if (isset($node['$ref'])) {
            return $this->reference($node, $depth, $refs);
        }

        $clean = [];

        foreach ($node as $key => $value) {
            $key = (string) $key;

            if (in_array($key, self::TEXT, true)) {
                if (is_string($value)) {
                    $clean[$key] = UntrustedText::clean($value, self::MAX_TEXT);
                }
            } elseif (in_array($key, self::VALUES, true)) {
                $clean[$key] = $value;
            } elseif (in_array($key, self::SCHEMA, true)) {
                $sub = $this->node($value, $depth + 1, $refs);

                // An empty subschema allows anything -- the same as leaving
                // the keyword out, which is what providers handle best.
                if ($sub !== [] && $sub !== true) {
                    $clean[$key] = $sub;
                }
            } elseif (in_array($key, self::SCHEMA_LIST, true)) {
                if (!is_array($value) || !array_is_list($value)) {
                    throw new InvalidToolException(sprintf('The tool\'s input schema has a malformed "%s".', $key));
                }

                $clean[$key] = array_map(
                    fn (mixed $sub): array|bool => $this->orAny($this->node($sub, $depth + 1, $refs)),
                    $value
                );
            } elseif (in_array($key, self::SCHEMA_MAP, true)) {
                if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                    throw new InvalidToolException(sprintf('The tool\'s input schema has a malformed "%s".', $key));
                }

                if (count($value) > self::MAX_PROPERTIES) {
                    throw new InvalidToolException(sprintf(
                        'The tool takes more than %d parameters.',
                        self::MAX_PROPERTIES
                    ));
                }

                $map = [];

                foreach ($value as $name => $sub) {
                    $map[(string) $name] = $this->orAny($this->node($sub, $depth + 1, $refs));
                }

                if ($map !== []) {
                    $clean[$key] = $map;
                }
            }

            // Everything else is dropped: $defs (resolved into place),
            // $schema, $id, $anchor, $comment, every "x-" extension, and
            // keywords no provider needs.
        }

        return $clean;
    }

    /**
     * Resolve a local reference in place.
     *
     * @param array<array-key,mixed> $node
     * @param list<string> $refs
     * @return array<string,mixed>|bool
     * @throws InvalidToolException
     */
    private function reference(array $node, int $depth, array $refs): array|bool
    {
        $ref = $node['$ref'];

        if (!is_string($ref) || !str_starts_with($ref, '#')) {
            throw new InvalidToolException('The tool\'s input schema refers to an external document.');
        }

        unset($node['$ref']);
        $siblings = $node === [] ? [] : $this->node($node, $depth, $refs);

        if (in_array($ref, $refs, true) || count($refs) >= self::MAX_REF_DEPTH) {
            // A recursive structure. Past this depth, accept any value
            // rather than expand it forever.
            return is_array($siblings) && $siblings !== [] ? $siblings : self::ANY;
        }

        $target = $this->resolve($ref);
        $resolved = $this->node($target, $depth + 1, [...$refs, $ref]);

        if (is_bool($resolved)) {
            return $resolved === false ? false : (is_array($siblings) && $siblings !== [] ? $siblings : self::ANY);
        }

        // Keywords beside a reference apply as well as the referenced ones;
        // on a clash the local one is the more specific.
        return (is_array($siblings) ? $siblings : []) + $resolved;
    }

    /**
     * @throws InvalidToolException
     */
    private function resolve(string $ref): mixed
    {
        $pointer = substr($ref, 1);

        if ($pointer === '') {
            return $this->root;
        }

        if (!str_starts_with($pointer, '/')) {
            // A named anchor rather than a path.
            throw new InvalidToolException(
                'The tool\'s input schema uses a reference this application cannot resolve.'
            );
        }

        $target = $this->root;

        foreach (explode('/', substr($pointer, 1)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($segment));

            if (!is_array($target) || !array_key_exists($segment, $target)) {
                throw new InvalidToolException('The tool\'s input schema refers to a definition it does not contain.');
            }

            $target = $target[$segment];
        }

        return $target;
    }

    /**
     * @param array<string,mixed>|bool $schema
     * @return array<string,mixed>|bool
     */
    private function orAny(array|bool $schema): array|bool
    {
        return $schema === [] || $schema === true ? self::ANY : $schema;
    }
}
