<?php

declare(strict_types=1);

namespace Presentation\Security;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Easy\Http\Message\StatusCode;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;

/**
 * Le mot de passe d'une présentation partagée, vérifié au même endroit pour
 * l'ouverture, la revue, les commentaires et les événements. Les essais
 * ratés sont comptés par lien et par adresse IP : un tiers ne peut plus
 * tenter des mots de passe à l'infini, ni bloquer les vrais destinataires
 * depuis une autre adresse (audit C2-33).
 */
final class ClientPresentationPasswordGuard
{
    private const SCOPE = 'client_presentation_password';
    private const FAILURES = 10;
    private const WINDOW_SECONDS = 900;

    public function __construct(private PersistentRateLimiter $limiter)
    {
    }

    /** La réponse de refus, ou null quand le mot de passe est accepté (ou qu'il n'y en a pas). */
    public function refusal(ClientPresentationEntity $presentation, string $password, ServerRequestInterface $request): ?ResponseInterface
    {
        $hash = (string) ($presentation->getMetadata()['share']['password_hash'] ?? '');
        if ($hash === '') {
            return null;
        }

        $who = (string) $presentation->getPublicToken() . '|' . self::clientIp($request);
        if ($this->limiter->isExhausted(self::SCOPE, $who, self::FAILURES, self::WINDOW_SECONDS)) {
            return $this->tooMany(self::WINDOW_SECONDS);
        }

        if (password_verify($password, $hash)) {
            return null;
        }

        $decision = $this->limiter->consume(self::SCOPE, $who, self::FAILURES, self::WINDOW_SECONDS);

        return $decision->allowed
            ? new JsonResponse(['message' => __('Incorrect password.')], StatusCode::FORBIDDEN)
            : $this->tooMany($decision->retryAfter);
    }

    private function tooMany(int $retryAfter): ResponseInterface
    {
        return new JsonResponse(
            ['message' => __('Too many attempts. Try again in a few minutes.')],
            StatusCode::TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $retryAfter]
        );
    }

    private static function clientIp(ServerRequestInterface $request): string
    {
        return (string) ($request->getAttribute(ClientIpMiddleware::class)
            ?? $request->getServerParams()['REMOTE_ADDR']
            ?? 'unknown');
    }
}
