<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Tool arguments the server also wants as request headers, from its
 * x-mcp-header annotations. On every call the client mirrors each such
 * argument into an Mcp-Param-{header} header, which the protocol requires.
 *
 * An annotation may sit on a nested property, as long as it is reached
 * through "properties" alone, so each entry records the full path to the
 * argument: ["config", "region"] reads arguments.config.region.
 */
#[ORM\Embeddable]
class HeaderParams implements JsonSerializable
{
    /** @var list<array{path:list<string>,header:string}>|null */
    #[ORM\Column(type: Types::JSON, name: 'header_params', nullable: true)]
    public readonly ?array $value;

    /**
     * @param array<mixed,mixed> $value Derived from a server's tool listing,
     *  so its shape is checked here rather than assumed.
     * @throws InvalidValueException
     */
    public function __construct(array $value = [])
    {
        $entries = [];

        foreach ($value as $entry) {
            $path = is_array($entry) ? ($entry['path'] ?? null) : null;
            $header = is_array($entry) ? ($entry['header'] ?? null) : null;

            if (
                !is_array($path) || $path === [] || !array_is_list($path)
                || !is_string($header) || $header === ''
            ) {
                throw new InvalidValueException(
                    'Each header parameter needs a property path and a header name.'
                );
            }

            foreach ($path as $segment) {
                if (!is_string($segment) || $segment === '') {
                    throw new InvalidValueException(
                        'A header parameter path is a list of property names.'
                    );
                }
            }

            $entries[] = ['path' => $path, 'header' => $header];
        }

        $this->value = $entries === [] ? null : $entries;
    }

    /** @return list<array{path:list<string>,header:string}> */
    public function all(): array
    {
        return $this->value ?? [];
    }

    /** @return list<array{path:list<string>,header:string}>|null */
    #[Override]
    public function jsonSerialize(): ?array
    {
        return $this->value;
    }
}
