<?php

declare(strict_types=1);

namespace Presentation\Security;

use Easy\Http\Message\StatusCode;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;

/**
 * Limits the password attempts on a shared presentation (C2-33): per
 * presentation link, so a password cannot be guessed from many addresses,
 * and per client address, so one visitor cannot try every link.
 */
class PublicPresentationUnlockLimiter
{
    public const PER_LINK = 10;
    public const PER_ADDRESS = 30;
    public const WINDOW_SECONDS = 900;

    public function __construct(
        private PersistentRateLimiter $limiter,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return JsonResponse|null The 429 answer to send, or null when the attempt may proceed. */
    public function refusal(ServerRequestInterface $request): ?JsonResponse
    {
        $link = trim((string) $request->getAttribute('token'));
        $address = trim((string) $request->getAttribute(ClientIpMiddleware::class));

        $decisions = [
            $this->limiter->consume(
                'presentation.unlock.link',
                $link !== '' ? $link : 'unknown',
                self::PER_LINK,
                self::WINDOW_SECONDS,
            ),
            $this->limiter->consume(
                'presentation.unlock.address',
                $address !== '' ? $address : 'unknown',
                self::PER_ADDRESS,
                self::WINDOW_SECONDS,
            ),
        ];

        $retryAfter = 0;
        foreach ($decisions as $decision) {
            if (!$decision->allowed) {
                $retryAfter = max($retryAfter, $decision->retryAfter);
            }
        }

        if ($retryAfter === 0) {
            return null;
        }

        $this->logger?->warning('Presentation unlock rate limit enforced.', [
            'operation' => 'presentation_unlock',
            'retry_after_seconds' => $retryAfter,
        ]);

        return new JsonResponse(
            ['message' => 'Trop de tentatives. Réessayez plus tard.'],
            StatusCode::TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retryAfter, 'Cache-Control' => 'no-store']
        );
    }
}
