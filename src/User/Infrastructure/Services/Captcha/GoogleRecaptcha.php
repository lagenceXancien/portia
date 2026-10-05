<?php

declare(strict_types=1);

namespace User\Infrastructure\Services\Captcha;

use Easy\Container\Attributes\Inject;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

class GoogleRecaptcha
{
    private const BASE_URL = 'https://www.google.com/recaptcha/api/siteverify';

    public function __construct(
        private ClientInterface $client,
        private RequestFactoryInterface $factory,

        #[Inject('option.recaptcha.secret_key')]
        private ?string $secretKey = null,
        #[Inject('option.site.domain')]
        private ?string $siteDomain = null,
    ) {
    }

    public function verifyToken(string $token): void
    {
        $request = $this->factory->createRequest(
            'POST',
            self::BASE_URL,
        );

        $body = $request->getBody();
        $body->write(
            http_build_query([
                'secret' => $this->secretKey,
                'response' => $token,
            ])
        );

        $request = $request
            ->withHeader(
                'Content-Type',
                'application/x-www-form-urlencoded'
            )->withBody($body);

        $response = $this->client->sendRequest($request);

        if ($response->getStatusCode() !== 200) {
            throw new VerificationFailedException();
        }

        $body = json_decode($response->getBody()->getContents());

        if (!is_object($body) || ($body->success ?? null) !== true) {
            throw new VerificationFailedException();
        }

        // A token solved on another site is a valid token for the same
        // secret: the answer must come from this site (C2-40).
        if (!$this->answersForThisSite($body)) {
            throw new VerificationFailedException();
        }
    }

    private function answersForThisSite(object $body): bool
    {
        $expected = $this->expectedHostname();
        $answered = strtolower(trim((string) ($body->hostname ?? '')));

        return $expected !== '' && $answered !== '' && hash_equals($expected, $answered);
    }

    /** The host of the configured site address, without its port, lowercased. */
    private function expectedHostname(): string
    {
        $domain = strtolower(trim((string) $this->siteDomain));
        if ($domain === '') {
            return '';
        }

        $host = parse_url('https://' . $domain, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }
}
