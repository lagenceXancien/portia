<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The request headers a connector expects, such as an API key.
 *
 * Only the names and whether each is required -- never a value. Values are
 * per user and live, encrypted, on each connection; a server definition is
 * shared across a workspace, so it must not carry anyone's key.
 */
#[ORM\Embeddable]
class HeaderSpecs implements JsonSerializable
{
    public const MAX = 4;

    /**
     * Headers that belong to HTTP or to the protocol itself. Letting a user
     * set them would break framing, or contradict the headers the client
     * must send to match each request body.
     */
    private const RESERVED = [
        'host',
        'content-length',
        'content-type',
        'transfer-encoding',
        'connection',
        'accept',
        'mcp-session-id',
        'mcp-protocol-version',
        'mcp-method',
        'mcp-name',
        'last-event-id',
    ];

    /** @var list<array{name:string,required:bool}> */
    #[ORM\Column(type: Types::JSON, name: 'header_specs')]
    private array $specs;

    /**
     * @param iterable<array{name?:mixed,required?:mixed}> $specs
     * @throws InvalidValueException
     */
    public function __construct(iterable $specs = [])
    {
        $normalised = [];
        $seen = [];

        foreach ($specs as $spec) {
            $name = trim((string) ($spec['name'] ?? ''));

            if ($name === '') {
                throw new InvalidValueException('Every header needs a name.');
            }

            // RFC 9110 token characters.
            if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,64}$/', $name)) {
                throw new InvalidValueException(sprintf(
                    '"%s" is not a valid header name.',
                    // The name failed validation, so it may hold a CR or LF:
                    // echoing that raw would let it forge lines in a log.
                    mb_substr(preg_replace('/[^\x21-\x7e]/', '?', $name) ?? '', 0, 64)
                ));
            }

            $key = strtolower($name);

            if (in_array($key, self::RESERVED, true) || str_starts_with($key, 'mcp-param-')) {
                throw new InvalidValueException(sprintf(
                    'The "%s" header is set by the connection itself and '
                        . 'cannot be configured.',
                    $name
                ));
            }

            if (isset($seen[$key])) {
                throw new InvalidValueException(sprintf(
                    'The "%s" header is listed twice.',
                    $name
                ));
            }

            $seen[$key] = true;
            $normalised[] = [
                'name' => $name,
                'required' => (bool) ($spec['required'] ?? true),
            ];
        }

        if (count($normalised) > self::MAX) {
            throw new InvalidValueException(sprintf(
                'A connector can have at most %d request headers.',
                self::MAX
            ));
        }

        $this->specs = $normalised;
    }

    /** @return list<array{name:string,required:bool}> */
    public function all(): array
    {
        return $this->specs;
    }

    /** @return list<string> */
    public function requiredNames(): array
    {
        return array_values(array_map(
            static fn(array $spec): string => $spec['name'],
            array_filter($this->specs, static fn(array $spec): bool => $spec['required'])
        ));
    }

    public function isEmpty(): bool
    {
        return $this->specs === [];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->specs;
    }
}
