<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Exceptions\ClientPresentationRecipientNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/api/public/presentations/[*:token]/events', method: RequestMethod::POST)]
class PublicClientPresentationEventRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    private const MAX_SECTION_EVENTS = 20;
    private const MAX_TRACKED_SECTIONS = 500;

    public function __construct(
        private Validator $validator,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private ClientPresentationPublicAccess $publicAccess
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'password' => 'sometimes|nullable|string|max:255',
            'block_ids' => 'sometimes|array',
            'recipient_token' => 'sometimes|nullable|string|max:255',
        ]);

        try {
            $presentation = $this->presentations->ofPublicToken((string) $request->getAttribute('token'));
        } catch (ClientPresentationNotFoundException) {
            return new JsonResponse(['ok' => false], StatusCode::NOT_FOUND);
        }

        if (!$presentation->isPubliclyReadable()) {
            return new JsonResponse(['ok' => false], StatusCode::FORBIDDEN);
        }

        $payload = (object) ($request->getParsedBody() ?: []);
        if (!$this->passwordMatches($presentation->getMetadata(), (string) ($payload->password ?? ''))) {
            return new JsonResponse(['ok' => false], StatusCode::FORBIDDEN);
        }

        $knownIds = array_flip($this->publicAccess->knownBlockIds($presentation));
        $blockIds = array_slice(array_values(array_filter(array_unique(array_map(
            static fn ($value): string => trim((string) $value),
            is_array($payload->block_ids ?? null) ? $payload->block_ids : []
        )), static fn (string $id): bool => $id !== '' && isset($knownIds[$id]))), 0, self::MAX_SECTION_EVENTS);

        $recipient = $this->recipientForToken(
            $presentation,
            trim((string) ($payload->recipient_token ?? ''))
        );
        $recipient?->markOpened();

        if ($blockIds || $recipient) {
            $metadata = $presentation->getMetadata();
            $analytics = is_array($metadata['analytics'] ?? null) ? $metadata['analytics'] : [];
            $views = is_array($analytics['section_views'] ?? null) ? $analytics['section_views'] : [];
            foreach ($blockIds as $blockId) {
                if (!isset($views[$blockId]) && count($views) >= self::MAX_TRACKED_SECTIONS) {
                    continue;
                }

                $views[$blockId] = ((int) ($views[$blockId] ?? 0)) + 1;
            }
            $analytics['section_views'] = $views;
            $presentation->setMetadata(array_replace($metadata, ['analytics' => $analytics]));
            $this->presentations->flush();
        }

        return new JsonResponse(['ok' => true]);
    }

    private function recipientForToken(
        ClientPresentationEntity $presentation,
        string $recipientToken
    ): ?ClientPresentationRecipientEntity {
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

    private function passwordMatches(array $metadata, string $password): bool
    {
        $hash = (string) (($metadata['share']['password_hash'] ?? '') ?: '');
        return $hash === '' || password_verify($password, $hash);
    }
}
