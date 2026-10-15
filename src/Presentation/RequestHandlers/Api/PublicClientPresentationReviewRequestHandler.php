<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Application\Services\ClientPresentationUnlockToken;
use ClientPresentation\Application\Services\ClientPresentationReviewAudit;
use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Exceptions\ClientPresentationRecipientNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Doctrine\ORM\OptimisticLockException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Resources\Api\ClientPresentationCommentResource;
use Presentation\Response\JsonResponse;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Email\EmailService;

#[Route(path: '/api/public/presentations/[*:token]/review', method: RequestMethod::POST)]
class PublicClientPresentationReviewRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    private CanonicalPublicUrl $publicUrls;

    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationPublicAccess $publicAccess,
        private ClientPresentationReviewAudit $reviewAudit,
        private EmailService $email,
        ?CanonicalPublicUrl $publicUrls = null,
        private ?ClientPresentationUnlockToken $unlockTokens = null,
    ) {
        $this->publicUrls = $publicUrls ?? new CanonicalPublicUrl();
        $this->unlockTokens ??= new ClientPresentationUnlockToken();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'status' => 'required|string|in:approved,changes_requested',
            'review_token' => 'required|string|max:255',
            'message' => 'sometimes|nullable|string|max:4000',
            'password' => 'sometimes|nullable|string|max:255',
        ]);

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

        $status = (string) ($payload->status ?? '');
        $reviewToken = trim((string) ($payload->review_token ?? ''));
        $recipient = $this->recipientForReviewToken($presentation, $reviewToken, $status);
        if (!$recipient) {
            return $this->invalidReviewToken();
        }

        $body = $request->getParsedBody();
        if (is_array($body) && (array_key_exists('name', $body) || array_key_exists('email', $body))) {
            throw new ValidationException(
                'L\'identité de validation est définie par l\'invitation nominative.',
                array_key_exists('email', $body) ? 'email' : 'name'
            );
        }

        $name = $recipient->getName();
        $email = $recipient->getEmail();
        $message = $status === ClientPresentationEntity::REVIEW_CHANGES_REQUESTED
            ? trim((string) ($payload->message ?? ''))
            : '';

        if ($status === ClientPresentationEntity::REVIEW_CHANGES_REQUESTED && $message === '') {
            throw new ValidationException('Décrivez les modifications demandées.', 'message');
        }

        if (!$recipient->consumeReviewToken($reviewToken, $status)) {
            return $this->invalidReviewToken();
        }

        $presentation->setReviewStatus($status);
        $this->reviewAudit->record(
            $presentation,
            $status,
            'recipient',
            (string) $recipient->getId(),
            $message !== ''
        );

        if ($status === ClientPresentationEntity::REVIEW_CHANGES_REQUESTED) {
            $this->comments->add(new ClientPresentationCommentEntity(
                $presentation,
                $name,
                $email,
                $message,
                $recipient
            ));
        }

        try {
            $this->presentations->flush();
        } catch (OptimisticLockException) {
            // A concurrent request already consumed this decision. No email
            // must be emitted by the losing request.
            return $this->invalidReviewToken();
        }
        $this->notifyOwner($request, $presentation, $status, $name, $email, $message);
        $this->notifyClient($request, $presentation, $status, $name, $email, $message);

        $commentResources = [];
        $comments = $this->comments
            ->filterByPresentation($presentation)
            ->sortByCreated(SortDirection::DESC);
        foreach ($comments as $comment) {
            $commentResources[] = (new ClientPresentationCommentResource($comment))->jsonSerialize();
        }

        // The password was just verified: the answer keeps the files reachable (C2-33).
        $unlockToken = $this->unlockTokens->issue($presentation);

        return new JsonResponse($this->publicAccess->resource($presentation, $commentResources, $unlockToken));
    }

    private function recipientForReviewToken(
        ClientPresentationEntity $presentation,
        string $reviewToken,
        string $status
    ): ?ClientPresentationRecipientEntity {
        if ($reviewToken === '') {
            return null;
        }

        try {
            $recipient = $this->recipients->ofReviewToken($reviewToken, $status);
        } catch (ClientPresentationRecipientNotFoundException) {
            return null;
        }

        if (!$recipient->getPresentation()->getId()->equals($presentation->getId())) {
            return null;
        }

        return $recipient->matchesReviewToken($reviewToken, $status) ? $recipient : null;
    }

    private function invalidReviewToken(): JsonResponse
    {
        return new JsonResponse(
            ['message' => 'Invitation de validation invalide ou expirée.'],
            StatusCode::FORBIDDEN,
            ['Cache-Control' => 'no-store']
        );
    }

    private function passwordMatches(array $metadata, string $password): bool
    {
        $hash = (string) (($metadata['share']['password_hash'] ?? '') ?: '');
        return $hash === '' || password_verify($password, $hash);
    }

    private function notifyOwner(
        ServerRequestInterface $request,
        ClientPresentationEntity $presentation,
        string $status,
        string $actorName,
        string $actorEmail,
        string $message
    ): void {
        $this->email->sendTemplate(
            $presentation->getUser()->getEmail()->value,
            '@emails/client-presentation-review-owner.twig',
            [
                'presentation' => $presentation,
                'status' => $status,
                'actor_name' => $actorName,
                'actor_email' => $actorEmail,
                'message' => $message,
                'presentation_url' => $this->absoluteUrl(
                    $request,
                    '/app/presentations/' . (string) $presentation->getId()
                ),
            ]
        );
    }

    private function notifyClient(
        ServerRequestInterface $request,
        ClientPresentationEntity $presentation,
        string $status,
        string $actorName,
        string $actorEmail,
        string $message
    ): void {
        $path = '/p/' . rawurlencode((string) $presentation->getPublicToken());

        $this->email->sendTemplate(
            $actorEmail,
            '@emails/client-presentation-review-receipt.twig',
            [
                'presentation' => $presentation,
                'status' => $status,
                'actor_name' => $actorName,
                'message' => $message,
                'public_url' => $this->absoluteUrl($request, $path),
            ]
        );
    }

    private function absoluteUrl(ServerRequestInterface $request, string $path): string
    {
        return $this->publicUrls->forPath($path);
    }
}
