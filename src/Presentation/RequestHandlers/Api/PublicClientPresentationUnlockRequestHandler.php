<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Application\Services\ClientPresentationUnlockToken;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Exceptions\ClientPresentationRecipientNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Resources\Api\ClientPresentationCommentResource;
use Presentation\Response\JsonResponse;
use Presentation\Security\PublicPresentationUnlockLimiter;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\SortDirection;

#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/api/public/presentations/[*:token]/unlock', method: RequestMethod::POST)]
class PublicClientPresentationUnlockRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationPublicAccess $publicAccess,
        private PublicPresentationUnlockLimiter $attempts,
        private ClientPresentationUnlockToken $unlockTokens,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'password' => 'sometimes|nullable|string|max:255',
            'recipient_token' => 'sometimes|nullable|string',
        ]);

        // Counted before anything is looked up: a guess costs an attempt
        // whether or not the link exists (C2-33).
        $refusal = $this->attempts->refusal($request);
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $presentation = $this->presentations->ofPublicToken((string) $request->getAttribute('token'));
        } catch (ClientPresentationNotFoundException) {
            return new JsonResponse(['message' => 'Présentation introuvable.'], StatusCode::NOT_FOUND);
        }

        if (!$presentation->isPubliclyReadable()) {
            return new JsonResponse(['message' => 'Présentation indisponible.'], StatusCode::FORBIDDEN);
        }

        $payload = (object) ($request->getParsedBody() ?: []);
        if (!$this->passwordMatches($presentation->getMetadata(), (string) ($payload->password ?? ''))) {
            return new JsonResponse(['message' => 'Mot de passe incorrect.'], StatusCode::FORBIDDEN);
        }

        $this->recordOpen($presentation, $this->recipientForToken($presentation, (string) ($payload->recipient_token ?? '')));

        $commentResources = [];
        foreach ($this->comments->filterByPresentation($presentation)->sortByCreated(SortDirection::DESC) as $comment) {
            $commentResources[] = (new ClientPresentationCommentResource($comment))->jsonSerialize();
        }

        // The proof of the password travels in the asset URLs: the files of
        // a protected presentation are served only with it (C2-33).
        $unlockToken = $this->unlockTokens->issue($presentation);
        $resource = $this->publicAccess->resource($presentation, $commentResources, $unlockToken);
        $resource['unlock_token'] = $unlockToken;

        return new JsonResponse($resource, StatusCode::OK, ['Cache-Control' => 'no-store']);
    }

    private function passwordMatches(array $metadata, string $password): bool
    {
        $hash = (string) (($metadata['share']['password_hash'] ?? '') ?: '');
        return $hash === '' || password_verify($password, $hash);
    }

    private function recipientForToken(ClientPresentationEntity $presentation, string $recipientToken): ?ClientPresentationRecipientEntity
    {
        $recipientToken = trim($recipientToken);
        if ($recipientToken === '') {
            return null;
        }

        try {
            $recipient = $this->recipients->ofToken($recipientToken);
        } catch (ClientPresentationRecipientNotFoundException) {
            return null;
        }

        return $recipient->getPresentation()->getId()->equals($presentation->getId())
            ? $recipient
            : null;
    }

    private function recordOpen(ClientPresentationEntity $presentation, ?ClientPresentationRecipientEntity $recipient): void
    {
        $metadata = $presentation->getMetadata();
        $analytics = is_array($metadata['analytics'] ?? null) ? $metadata['analytics'] : [];
        $analytics['link_opens'] = ((int) ($analytics['link_opens'] ?? 0)) + 1;
        $analytics['last_opened_at'] = date(DATE_ATOM);
        $presentation->setMetadata(array_replace($metadata, ['analytics' => $analytics]));

        $recipient?->markOpened();

        $this->presentations->flush();
    }
}
