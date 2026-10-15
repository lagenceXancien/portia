<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Providers;

use Application;
use Psr\Http\Client\ClientInterface;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Http\GuardedHttpClient;
use Shared\Infrastructure\ServiceProviderInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class HttpClientServiceProvider implements ServiceProviderInterface
{
    /**
     * @inheritDoc
     */
    public function register(Application $app): void
    {
        $nativeClient = HttpClient::create();
        $psrClient = new Psr18Client($nativeClient);

        $app
            ->set(HttpClientInterface::class, $nativeClient)
            ->set(ClientInterface::class, $psrClient->withOptions([
                // Idle timeout: how long a silent connection is tolerated.
                'timeout' => 600,
                // Total wall-clock ceiling. Without it a server that trickles
                // a byte every few minutes holds the request open forever —
                // and provider synchronization runs inside library reads
                // (ReadItemRequestHandler), so that hang lands on a user
                // waiting for a page, not on a background job.
                'max_duration' => 600,
                // Authenticated provider requests must never forward custom
                // secret headers through an automatic redirect.
                'max_redirects' => 0,
            ]));

        // For URLs a user supplied. Refuses private and reserved addresses
        // and re-checks every redirect.
        $app->set(GuardedClientInterface::class, GuardedHttpClient::class);
    }
}
