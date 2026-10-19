<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Security;

final class SensitiveValueRedactor
{
    private const SENSITIVE_KEY_PATTERN = '/(?:authorization|api[_-]?key|token|secret|password'
        . '|cookie|raw|content|body|excerpt|prompt)/i';

    /** @param array<string|int,mixed> $context @return array<string|int,mixed> */
    public function redact(array $context): array
    {
        $redacted = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                $redacted[$key] = '[REDACTED]';
                continue;
            }
            $redacted[$key] = is_array($value) ? $this->redact($value) : $this->safeScalar($value);
        }
        return $redacted;
    }

    private function safeScalar(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_substr($value, 0, 1000);
        }
        return is_scalar($value) || $value === null ? $value : '[UNSERIALIZABLE]';
    }
}
