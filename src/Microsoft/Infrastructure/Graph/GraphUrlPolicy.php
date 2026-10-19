<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

use Microsoft\Application\Graph\GraphClientException;

final class GraphUrlPolicy
{
    private const HOST = 'graph.microsoft.com';

    public function resolve(string $pathOrNextLink): string
    {
        if (str_starts_with($pathOrNextLink, '/')) {
            if (!str_starts_with($pathOrNextLink, '/v1.0/')) {
                throw new GraphClientException('GRAPH_URL_REJECTED', 'The Microsoft Graph target is not allowed.');
            }
            $url = 'https://' . self::HOST . $pathOrNextLink;
        } else {
            $url = $pathOrNextLink;
        }
        $parts = parse_url($url);
        if (
            $parts === false
            || ($parts['scheme'] ?? null) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== self::HOST
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || !str_starts_with((string) ($parts['path'] ?? ''), '/v1.0/')
            || str_contains(rawurldecode((string) ($parts['path'] ?? '')), '..')
        ) {
            throw new GraphClientException('GRAPH_URL_REJECTED', 'The Microsoft Graph target is not allowed.');
        }

        return $url;
    }
}
