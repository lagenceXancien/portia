<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The names of the tools a server offers, for its listing page, known before
 * anyone connects -- from the catalogue, or typed in by the administrator.
 *
 * Display only. What a member can actually use is what their own connection
 * discovers; this list grants nothing.
 */
#[ORM\Embeddable]
class ToolPreview implements JsonSerializable
{
    public const MAX = 200;
    public const MAX_NAME_LENGTH = 128;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON, name: 'tool_preview')]
    private array $names;

    /**
     * @param iterable<mixed> $names
     * @throws InvalidValueException
     */
    public function __construct(iterable $names = [])
    {
        $clean = [];

        foreach ($names as $name) {
            $name = trim((string) $name);

            if ($name === '' || isset($clean[$name])) {
                continue;
            }

            if (mb_strlen($name) > self::MAX_NAME_LENGTH || preg_match('/[\x00-\x1f\x7f]/', $name)) {
                throw new InvalidValueException(sprintf(
                    'A tool name must be a single line of at most %d characters.',
                    self::MAX_NAME_LENGTH
                ));
            }

            $clean[$name] = true;
        }

        if (count($clean) > self::MAX) {
            throw new InvalidValueException(sprintf(
                'A connector can list at most %d tools.',
                self::MAX
            ));
        }

        $this->names = array_keys($clean);
    }

    /** @return list<string> */
    public function all(): array
    {
        return $this->names;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->names;
    }
}
