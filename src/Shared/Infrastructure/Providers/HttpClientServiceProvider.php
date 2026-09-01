<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Providers;

use Application;
use Psr\Http\Client\ClientInterface;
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
                'timeout' => 600,
                // Authenticated provider requests must never forward custom
                // secret headers through an automatic redirect.
                'max_redirects' => 0,
            ]));
    }
}
