<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

use InvalidArgumentException;

final readonly class GraphScopeSet
{
    public const SITES_SELECTED = 'Sites.Selected';
    public const OFFLINE_ACCESS = 'offline_access';
    public const OPENID = 'openid';
    public const PROFILE = 'profile';
    public const DEFAULT = 'https://graph.microsoft.com/.default';

    /** @var list<string> */
    public array $values;

    /**
     * @param iterable<string> $values
     */
    public function __construct(iterable $values, GraphAccessMode $mode)
    {
        $normalized = [];
        foreach ($values as $value) {
            $value = trim($value);
            if ($value === '' || preg_match('/[\x00-\x20]/', $value) === 1) {
                throw new InvalidArgumentException('Invalid Microsoft Graph scope.');
            }
            $normalized[$value] = true;
        }
        $values = array_keys($normalized);
        sort($values);

        $allowed = $mode === GraphAccessMode::DELEGATED
            ? [self::SITES_SELECTED, self::OFFLINE_ACCESS, self::OPENID, self::PROFILE]
            : [self::DEFAULT];
        if (array_diff($values, $allowed) !== [] || array_diff($allowed, $values) !== []) {
            throw new InvalidArgumentException('Microsoft Graph scopes do not match the least-privilege profile.');
        }

        $this->values = $values;
    }

    public static function delegated(): self
    {
        return new self([
            self::SITES_SELECTED,
            self::OFFLINE_ACCESS,
            self::OPENID,
            self::PROFILE,
        ], GraphAccessMode::DELEGATED);
    }

    public static function service(): self
    {
        return new self([self::DEFAULT], GraphAccessMode::SERVICE);
    }

    /**
     * Token responses may qualify Graph scopes with their resource URI.
     * Identity scopes are optional in token metadata; data access must remain selected.
     *
     * @param list<string> $scopes
     */
    public static function acceptsDelegatedTokenScopes(array $scopes): bool
    {
        $normalized = [];
        foreach ($scopes as $scope) {
            if (!is_string($scope)) {
                return false;
            }
            $prefix = 'https://graph.microsoft.com/';
            $normalized[] = str_starts_with($scope, $prefix) ? substr($scope, strlen($prefix)) : $scope;
        }
        return in_array(self::SITES_SELECTED, $normalized, true)
            && array_diff($normalized, [
                self::SITES_SELECTED, self::OFFLINE_ACCESS, self::OPENID, self::PROFILE, 'email',
            ]) === [];
    }

    public function asOAuthValue(): string
    {
        return implode(' ', $this->values);
    }

    public function contains(string $scope): bool
    {
        return in_array($scope, $this->values, true);
    }
}
