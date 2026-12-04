<?php

declare(strict_types=1);

namespace Realtime\Application;

/** What someone who opens a connection showed: the headers the event server passes on, nothing else. */
final class ConnectionAttempt
{
    /** @var array<string, string> */
    private array $headers = [];

    /** @param array<array-key, mixed> $headers Name => values, as the event server sends them */
    public function __construct(array $headers)
    {
        foreach ($headers as $name => $values) {
            $value = is_array($values) ? reset($values) : $values;
            if (is_string($value)) {
                $this->headers[strtolower((string) $name)] = $value;
            }
        }
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** The token of an "Authorization: Bearer" header, or null when there is none or it is malformed. */
    public function bearerToken(): ?string
    {
        $found = preg_match(
            '/\ABearer ([A-Za-z0-9._~+\/=-]{1,512})\z/',
            $this->header('authorization') ?? '',
            $matches,
        );

        return $found === 1 ? $matches[1] : null;
    }
}
