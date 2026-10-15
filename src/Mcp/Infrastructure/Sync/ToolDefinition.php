<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Sync;

use Mcp\Domain\ValueObjects\Annotations;
use Mcp\Domain\ValueObjects\Description;
use Mcp\Domain\ValueObjects\HeaderParams;
use Mcp\Domain\ValueObjects\JsonSchema;
use Mcp\Domain\ValueObjects\Title;
use Mcp\Domain\ValueObjects\ToolName;
use Mcp\Domain\ValueObjects\ToolVisibility;
use Mcp\Domain\ValueObjects\UiResourceUri;
use Mcp\Domain\ValueObjects\Validity;
use Mcp\Infrastructure\Security\UntrustedText;
use Mcp\Infrastructure\Sync\Exceptions\InvalidToolException;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * One tool from a server's listing, cleaned and checked, ready to be stored.
 *
 * A tool that fails a check is still kept, marked invalid with the reason,
 * so the user sees why the server's tool count and theirs differ.
 */
final class ToolDefinition
{
    private const MAX_TITLE = 255;
    private const MAX_DESCRIPTION = 4096;

    /** The annotation keys the protocol defines; anything else is dropped. */
    private const ANNOTATIONS = ['title', 'readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'];

    private function __construct(
        public readonly ToolName $name,
        public readonly Title $title,
        public readonly Description $description,
        public readonly JsonSchema $inputSchema,
        public readonly JsonSchema $outputSchema,
        public readonly Annotations $annotations,
        public readonly HeaderParams $headerParams,
        public readonly UiResourceUri $uiResourceUri,
        public readonly ToolVisibility $visibility,
        public readonly Validity $validity,
    ) {
    }

    /**
     * @param array<array-key,mixed> $tool One entry of a tools/list result.
     * @return self|null Null for an entry without a usable name, which
     *  cannot even be listed.
     */
    public static function fromListing(
        array $tool,
        SchemaSanitiser $sanitiser,
        HeaderParamReader $headers,
    ): ?self {
        $name = $tool['name'] ?? null;

        if (!is_string($name) || trim($name) === '') {
            return null;
        }

        try {
            $name = new ToolName($name);
        } catch (InvalidValueException) {
            return null;
        }

        $annotations = self::annotations($tool['annotations'] ?? null);
        $title = self::text($tool['title'] ?? null, self::MAX_TITLE)
            ?? self::text($annotations['title'] ?? null, self::MAX_TITLE);

        $validity = Validity::valid();
        $input = new JsonSchema();
        $params = new HeaderParams();
        $visibility = self::visibility($tool['_meta'] ?? null);

        try {
            self::checkName($name);
            self::checkVisibility($visibility);
            $raw = $tool['inputSchema'] ?? null;
            $params = $headers->read(is_array($raw) ? $raw : null);
            $input = new JsonSchema($sanitiser->input($raw));
        } catch (InvalidToolException $e) {
            $validity = Validity::invalid($e->getMessage());
            $params = new HeaderParams();
        }

        return new self(
            $name,
            new Title($title),
            new Description(self::text($tool['description'] ?? null, self::MAX_DESCRIPTION)),
            $input,
            new JsonSchema($sanitiser->output($tool['outputSchema'] ?? null)),
            new Annotations($annotations),
            $params,
            self::uiResourceUri($tool['_meta'] ?? null),
            $visibility,
            $validity,
        );
    }

    /**
     * Names are passed back to the server as they are, so they only need to
     * be sendable -- but a name no reader could make sense of is refused.
     *
     * @throws InvalidToolException
     */
    private static function checkName(ToolName $name): void
    {
        if (strlen($name->value) > 128 || preg_match('/[\x00-\x1F\x7F]/', $name->value)) {
            throw new InvalidToolException('The tool\'s name is too long or contains control characters.');
        }
    }

    /**
     * A tool neither the model nor an interface may call is of no use.
     * One only its interface may call is fine: it is simply never offered
     * to the model.
     *
     * @throws InvalidToolException
     */
    private static function checkVisibility(ToolVisibility $visibility): void
    {
        if (!$visibility->isModelVisible() && !$visibility->isAppVisible()) {
            throw new InvalidToolException('The server does not let anyone call this tool.');
        }
    }

    /**
     * "_meta.ui.visibility"; absent means both, as the protocol defines.
     */
    private static function visibility(mixed $meta): ToolVisibility
    {
        $visibility = is_array($meta) && is_array($meta['ui'] ?? null)
            ? ($meta['ui']['visibility'] ?? null)
            : null;

        return new ToolVisibility(is_array($visibility) ? $visibility : null);
    }

    /**
     * The interface the tool asks its host to show. Read from the MCP Apps
     * key, its earlier flat spelling, and the key ChatGPT apps use. One that
     * is not a ui:// resource is ignored: there is nothing to tell the model
     * about an interface that could not be shown anywhere.
     */
    private static function uiResourceUri(mixed $meta): UiResourceUri
    {
        if (!is_array($meta)) {
            return new UiResourceUri();
        }

        $candidates = [
            is_array($meta['ui'] ?? null) ? ($meta['ui']['resourceUri'] ?? null) : null,
            $meta['ui/resourceUri'] ?? null,
            $meta['openai/outputTemplate'] ?? null,
        ];

        foreach ($candidates as $uri) {
            if (!is_string($uri)) {
                continue;
            }

            try {
                return new UiResourceUri($uri);
            } catch (InvalidValueException) {
                continue;
            }
        }

        return new UiResourceUri();
    }

    /**
     * @return array<string,string|bool>
     */
    private static function annotations(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $clean = [];

        foreach (self::ANNOTATIONS as $key) {
            if (is_bool($value[$key] ?? null)) {
                $clean[$key] = $value[$key];
            } elseif ($key === 'title' && ($title = self::text($value[$key] ?? null, self::MAX_TITLE)) !== null) {
                $clean[$key] = $title;
            }
        }

        return $clean;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = UntrustedText::clean($value, $max);

        return $value === '' ? null : $value;
    }
}
