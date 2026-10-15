<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Security;

use Ai\Infrastructure\Services\WebResearch\ValidatedPublicUrl;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;

final class WatchUrlGuard
{
    public const MAX_REDIRECTS = 5;

    public function __construct(private WebResearchUrlGuard $guard)
    {
    }

    public function validate(string $url): ValidatedPublicUrl
    {
        return $this->guard->validate($url);
    }

    public function validateRedirect(
        ValidatedPublicUrl $current,
        string $location,
        int $redirectCount,
    ): ValidatedPublicUrl {
        if ($redirectCount < 1 || $redirectCount > self::MAX_REDIRECTS) {
            throw new WebResearchRequestException('Web redirect limit exceeded.');
        }

        return $this->guard->validate($this->resolve($current->url, trim($location)));
    }

    public function revalidatePinned(ValidatedPublicUrl $validated): ValidatedPublicUrl
    {
        $current = $this->guard->validate($validated->url);
        $expected = $validated->ips;
        $actual = $current->ips;
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw new WebResearchRequestException('URL address changed during validation.');
        }
        return $current;
    }

    private function resolve(string $baseUrl, string $location): string
    {
        if ($location === '') {
            throw new WebResearchRequestException('Redirect location is empty.');
        }
        if ($this->hasScheme($location)) {
            return $location;
        }

        $base = $this->baseParts($baseUrl);
        if (str_starts_with($location, '//')) {
            return $base['scheme'] . ':' . $location;
        }

        return $this->resolveAgainstBase($base, $location);
    }

    private function hasScheme(string $location): bool
    {
        $parts = parse_url($location);

        return is_array($parts) && isset($parts['scheme']);
    }

    /**
     * @return array{scheme:string,host:string,port?:int,path?:string}
     */
    private function baseParts(string $baseUrl): array
    {
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new WebResearchRequestException('Redirect base URL is invalid.');
        }

        /** @var array{scheme:string,host:string,port?:int,path?:string} $parts */
        return $parts;
    }

    /**
     * @param array{scheme:string,host:string,port?:int,path?:string} $base
     */
    private function resolveAgainstBase(array $base, string $location): string
    {
        $authority = $this->authority($base);
        if (str_starts_with($location, '/')) {
            return $authority . $location;
        }
        if (str_starts_with($location, '?')) {
            return $authority . ($base['path'] ?? '/') . $location;
        }

        $directory = rtrim(
            str_replace('\\', '/', dirname((string) ($base['path'] ?? '/'))),
            '/',
        );

        return $authority . ($directory === '' ? '' : $directory) . '/' . $location;
    }

    /**
     * @param array{scheme:string,host:string,port?:int,path?:string} $base
     */
    private function authority(array $base): string
    {
        $authority = $base['scheme'] . '://' . $base['host'];

        return isset($base['port'])
            ? $authority . ':' . $base['port']
            : $authority;
    }
}
