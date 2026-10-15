<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Where to read more about a connector: its documentation, where to get
 * help, and its privacy policy. Each is optional and must be an https URL --
 * these are shown to members as links, so a javascript: or http: address
 * has no place here.
 */
#[ORM\Embeddable]
class ConnectorLinks implements JsonSerializable
{
    public const KEYS = ['documentation', 'support', 'privacy'];

    /** @var array<string,string> */
    #[ORM\Column(type: Types::JSON, name: 'links')]
    private array $links;

    /**
     * @param array<string,mixed> $links keyed by {@see KEYS}; others refused
     * @throws InvalidValueException
     */
    public function __construct(array $links = [])
    {
        $clean = [];

        foreach ($links as $key => $url) {
            if (!in_array($key, self::KEYS, true)) {
                throw new InvalidValueException(sprintf(
                    '"%s" is not a kind of connector link.',
                    mb_substr((string) $key, 0, 32)
                ));
            }

            $url = self::normalise(is_string($url) ? $url : null, $key);

            if ($url !== null) {
                $clean[$key] = $url;
            }
        }

        $this->links = $clean;
    }

    public function get(string $key): ?string
    {
        return $this->links[$key] ?? null;
    }

    /**
     * An https URL of at most 512 characters, or null for an empty one.
     *
     * @throws InvalidValueException
     */
    public static function normalise(?string $url, string $label): ?string
    {
        $url = $url === null ? null : trim($url);

        if ($url === null || $url === '') {
            return null;
        }

        if (
            strlen($url) > 512
            || !preg_match('#^https://[^\s/?\#]+[^\s]*$#i', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            throw new InvalidValueException(sprintf(
                'The %s link must be an https URL of at most 512 characters.',
                $label
            ));
        }

        return $url;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $out = [];

        foreach (self::KEYS as $key) {
            $out[$key] = $this->links[$key] ?? null;
        }

        return $out;
    }
}
