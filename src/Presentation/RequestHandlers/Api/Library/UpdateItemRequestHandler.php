<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ClassificationEntity;
use Ai\Domain\Entities\CodeDocumentEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMetadataPolicy;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\IsolatedVoiceEntity;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Container\Attributes\Inject;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\Api\ClassificationResource;
use Presentation\Resources\Api\CodeDocumentResource;
use Presentation\Resources\Api\CompositionResource;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Resources\Api\DocumentResource;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\IsolatedVoiceResource;
use Presentation\Resources\Api\MemoryResource;
use Presentation\Resources\Api\SpeechResource;
use Presentation\Resources\Api\TranscriptionResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateItemRequestHandler extends LibraryApi implements
    RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private LegacyContentMigrator $legacyContentMigrator,
        private ProviderMetadataPolicy $providerMetadataPolicy,
        #[Inject('config.security.provider_metadata_writes_enabled')]
        private bool $providerMetadataWritesEnabled = false,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        $payload = (object) $request->getParsedBody();

        $cmd = new UpdateLibraryItemCommand(
            $request->getAttribute('id'),
        );

        if (property_exists($payload, 'title')) {
            $cmd->setTitle($payload->title);
        }

        if (property_exists($payload, 'content')) {
            $cmd->setContent($payload->content);
        }

        if (property_exists($payload, 'visibility')) {
            $cmd->setVisibility($payload->visibility);
        }

        if (property_exists($payload, 'meta')) {
            foreach ($payload->meta as $key => $value) {
                if (!is_string($key) || !is_string($value)) {
                    continue;
                }

                if ($this->providerMetadataPolicy->isReserved($key)) {
                    $this->logger?->warning('Reserved library metadata write rejected', [
                        'reason' => 'provider_metadata',
                        'key_digest' => hash(
                            'sha256',
                            strtolower(trim($key)),
                        ),
                        'item_digest' => hash(
                            'sha256',
                            (string) $request->getAttribute('id'),
                        ),
                    ]);

                    throw new HttpException(
                        $this->providerMetadataWritesEnabled
                            ? 'Provider metadata is read-only.'
                            : 'Provider metadata writes are temporarily disabled.',
                        $this->providerMetadataWritesEnabled
                            ? StatusCode::FORBIDDEN
                            : StatusCode::SERVICE_UNAVAILABLE,
                        'meta.' . $key,
                        errorCode: 'reserved_provider_metadata',
                    );
                }

                $cmd->addMeta($key, $value);
            }
        }

        if (property_exists($payload, 'is_pinned')) {
            $cmd->setPinned((bool) $payload->is_pinned);
        }

        if (
            property_exists($payload, 'temporary')
            && $payload->temporary === false
        ) {
            $cmd->requestPermanent();
        }

        try {
            /** @var AbstractLibraryItemEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        }

        if ($item instanceof ConversationEntity) {
            $this->legacyContentMigrator->migrateConversation($item);
        }

        match (true) {
            $item instanceof CodeDocumentEntity => $resource = new CodeDocumentResource($item),
            $item instanceof TranscriptionEntity => $resource = new TranscriptionResource($item),
            $item instanceof SpeechEntity => $resource = new SpeechResource($item),
            $item instanceof ImageEntity => $resource = new ImageResource($item),
            $item instanceof VideoEntity => $resource = new VideoResource($item),
            $item instanceof ConversationEntity => $resource = new ConversationResource($item),
            $item instanceof IsolatedVoiceEntity => $resource = new IsolatedVoiceResource($item),
            $item instanceof ClassificationEntity => $resource = new ClassificationResource($item),
            $item instanceof CompositionEntity => $resource = new CompositionResource($item),
            $item instanceof MemoryEntity => $resource = new MemoryResource($item),
            default => $resource = new DocumentResource($item),
        };

        return new JsonResponse($resource);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'title' => 'sometimes|nullable|string|max:255',
            'content' => 'sometimes|string',
            'visibility' => 'integer|in:0,1',
            'meta' => 'sometimes|array',
            'temporary' => 'sometimes|boolean',
            'is_pinned' => 'sometimes|boolean'
        ]);

        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $parsedBody = $req->getParsedBody();
        $hasVisibility = is_array($parsedBody)
            ? array_key_exists('visibility', $parsedBody)
            : (is_object($parsedBody) && property_exists($parsedBody, 'visibility'));

        $permission = $hasVisibility
            ? Permission::LIBRARY_ITEM_DELETE
            : Permission::LIBRARY_ITEM_EDIT;

        $this->ac->denyUnlessGranted(
            $permission,
            $user,
            $req->getAttribute("id")
        );
    }
}
