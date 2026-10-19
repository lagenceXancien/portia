<?php

declare(strict_types=1);

namespace Mcp\Domain\Services;

use Mcp\Domain\ValueObjects\HeaderSpecs;
use SensitiveParameter;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Checks request header values against the headers a connector declares.
 *
 * Only declared headers can be given a value -- a connector cannot be made
 * to send, say, a Cookie its definition never mentioned -- and values are
 * refused if they could break the request apart.
 */
final class HeaderValuesPolicy
{
    private const MAX_LENGTH = 8192;

    /**
     * @param array<array-key,mixed> $values Header name => value.
     * @param bool $requireAll Whether every required header must have a
     *  value. Not for shared values, which may cover only some headers.
     * @return array<string,string> The values, keyed by the declared name.
     * @throws InvalidValueException
     */
    public function normalise(
        HeaderSpecs $specs,
        #[SensitiveParameter]
        array $values,
        bool $requireAll = true,
    ): array {
        $declared = [];

        foreach ($specs->all() as $spec) {
            $declared[strtolower($spec['name'])] = $spec;
        }

        $clean = [];

        foreach ($values as $name => $value) {
            $spec = $declared[strtolower((string) $name)] ?? null;

            if ($spec === null) {
                throw new InvalidValueException(sprintf(
                    'This connector does not use a "%s" header.',
                    mb_substr(preg_replace('/[^\x21-\x7e]/', '?', (string) $name) ?? '', 0, 64)
                ));
            }

            if ($value === null || $value === '') {
                continue;
            }

            if (
                !is_string($value)
                || strlen($value) > self::MAX_LENGTH
                || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value)
            ) {
                // Never echo the value: it is a credential.
                throw new InvalidValueException(sprintf(
                    'The value for the "%s" header is not valid.',
                    $spec['name']
                ));
            }

            $clean[$spec['name']] = $value;
        }

        if ($requireAll) {
            foreach ($specs->requiredNames() as $name) {
                if (!isset($clean[$name])) {
                    throw new InvalidValueException(sprintf(
                        'A value for the "%s" header is required.',
                        $name
                    ));
                }
            }
        }

        return $clean;
    }

    /**
     * A user's values after an edit: new values replace saved ones, blank
     * ones keep what was saved, and every required header must end up with
     * a value -- the user's own, or one the administrator shares.
     *
     * @param array<string,string> $saved The user's values so far.
     * @param array<array-key,mixed> $values The values entered now.
     * @param list<string> $shared Headers with a shared value.
     * @return array<string,string>
     * @throws InvalidValueException
     */
    public function merge(
        HeaderSpecs $specs,
        #[SensitiveParameter]
        array $saved,
        #[SensitiveParameter]
        array $values,
        array $shared = [],
    ): array {
        $declared = [];

        foreach ($specs->all() as $spec) {
            $declared[strtolower($spec['name'])] = $spec['name'];
        }

        // Values for headers since removed from the definition are dropped.
        $kept = [];

        foreach ($saved as $name => $value) {
            $key = $declared[strtolower($name)] ?? null;

            if ($key !== null) {
                $kept[$key] = $value;
            }
        }

        $merged = array_merge($kept, $this->normalise($specs, $values, false));
        $covered = array_map(
            'strtolower',
            array_merge(array_keys($merged), $shared)
        );

        foreach ($specs->requiredNames() as $name) {
            if (!in_array(strtolower($name), $covered, true)) {
                throw new InvalidValueException(sprintf(
                    'A value for the "%s" header is required.',
                    $name
                ));
            }
        }

        return $merged;
    }
}
