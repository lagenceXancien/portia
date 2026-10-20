<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\EmptyResponse;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/webhooks/falai/[uuid:id]', method: RequestMethod::POST)]
class WebhookRequestHandler implements RequestHandlerInterface
{
    private const MAX_BODY_BYTES = 1024 * 1024;

    public function __construct(
        private Dispatcher $dispatcher,
        private ContainerInterface $container,
        private EntityManagerInterface $em,
        private WebhookSignatureVerifier $signatureVerifier,
        private CacheInterface $cache,
        #[Inject('config.security.provider_webhooks_enabled')]
        private bool $webhooksEnabled = false,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->webhooksEnabled) {
            $this->logRejection($request, 'feature_disabled');
            throw new HttpException(
                'Provider webhooks are temporarily disabled.',
                StatusCode::SERVICE_UNAVAILABLE,
            );
        }

        try {
            $this->signatureVerifier->prevalidateHeaders($request);
        } catch (InvalidWebhookSignatureException) {
            $this->logRejection($request, 'signature_headers');
            throw new HttpException(
                'Invalid webhook signature.',
                StatusCode::FORBIDDEN,
            );
        }

        $contents = $this->readBoundedBody($request);
        try {
            $verified = $this->signatureVerifier->verify($request, $contents);
        } catch (InvalidWebhookSignatureException) {
            $this->logRejection($request, 'signature');
            throw new HttpException(
                'Invalid webhook signature.',
                StatusCode::FORBIDDEN,
            );
        }

        $data = json_decode($contents);
        if (!$data || !isset($data->request_id)) {
            $this->logRejection($request, 'payload');
            throw new HttpException(
                'Invalid request',
                StatusCode::BAD_REQUEST
            );
        }

        if (!hash_equals($verified->requestId, (string) $data->request_id)) {
            $this->logRejection($request, 'request_id');
            throw new HttpException(
                'Invalid request',
                StatusCode::BAD_REQUEST
            );
        }

        $id = $request->getAttribute('id');

        $cacheKey = 'security.fal_webhook.' . $verified->replayDigest;
        try {
            if ($this->cache->get($cacheKey) !== null) {
                $this->logRejection($request, 'replay');
                throw new HttpException(
                    'Webhook was already received.',
                    StatusCode::CONFLICT,
                );
            }

            if (!$this->cache->set($cacheKey, 'processing', 600)) {
                throw new \RuntimeException('Unable to reserve webhook replay key.');
            }
        } catch (HttpException $error) {
            throw $error;
        } catch (\Throwable) {
            $this->logRejection($request, 'replay_store');
            throw new HttpException(
                'Webhook verification is temporarily unavailable.',
                StatusCode::SERVICE_UNAVAILABLE,
            );
        }

        try {
            $this->em->wrapInTransaction(function () use (
                $id,
                $data,
                $verified,
                $request,
            ): void {
                try {
                    $entity = $this->readLibraryItem(
                        new ReadLibraryItemCommand($id),
                    );
                } catch (LibraryItemNotFoundException) {
                    throw new NotFoundException();
                }

                // Refresh under a database write lock so a second worker sees
                // the durable digest committed by the first before any effect.
                $this->em->refresh($entity, LockMode::PESSIMISTIC_WRITE);

                if (
                    !hash_equals(
                        (string) $entity->getMeta('falai_id'),
                        (string) $data->request_id,
                    )
                ) {
                    throw new HttpException(
                        'Invalid request',
                        StatusCode::BAD_REQUEST,
                    );
                }

                $processedDigests = $entity->getMeta('falai_webhook_digests');
                $processedDigests = is_array($processedDigests)
                    ? array_values(array_filter(
                        $processedDigests,
                        static fn(mixed $digest): bool => is_string($digest),
                    ))
                    : [];
                if (in_array($verified->replayDigest, $processedDigests, true)) {
                    $this->logRejection($request, 'replay');
                    throw new HttpException(
                        'Webhook was already received.',
                        StatusCode::CONFLICT,
                    );
                }

                if ($entity instanceof VideoEntity) {
                    $processor = $this->container->get(VideoWebhookProcessor::class);
                    $processor($entity, $data);
                } elseif ($entity instanceof ImageEntity) {
                    $processor = $this->container->get(ImageWebhookProcessor::class);
                    $processor($entity, $data);
                } else {
                    throw new NotFoundException();
                }

                $processedDigests[] = $verified->replayDigest;
                $entity->addMeta(
                    'falai_webhook_digests',
                    array_slice(
                        array_values(array_unique($processedDigests)),
                        -32,
                    ),
                );
            });
        } catch (\Throwable $error) {
            try {
                $this->cache->delete($cacheKey);
            } catch (\Throwable) {
                $this->logRejection($request, 'replay_cleanup');
            }
            throw $error;
        }

        try {
            if (!$this->cache->set($cacheKey, 'processed', 86400)) {
                $this->logRejection($request, 'replay_store');
            }
        } catch (\Throwable) {
            // The durable entity marker above remains authoritative if the
            // short-lived cache is unavailable after a successful flush.
            $this->logRejection($request, 'replay_store');
        }

        return new EmptyResponse();
    }

    private function readBoundedBody(
        ServerRequestInterface $request,
    ): string {
        $contentLength = trim($request->getHeaderLine('Content-Length'));
        if ($contentLength !== '' && !ctype_digit($contentLength)) {
            $this->logRejection($request, 'content_length');
            throw new HttpException('Invalid request', StatusCode::BAD_REQUEST);
        }

        if ($contentLength !== '' && (int) $contentLength > self::MAX_BODY_BYTES) {
            $this->logRejection($request, 'body_size');
            throw new HttpException(
                'Webhook payload is too large.',
                StatusCode::PAYLOAD_TOO_LARGE,
            );
        }

        $stream = $request->getBody();
        $contents = '';
        while (!$stream->eof()) {
            $remaining = self::MAX_BODY_BYTES + 1 - strlen($contents);
            if ($remaining < 1) {
                break;
            }

            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '') {
                // php://input only reports EOF after an empty read: the read
                // above can reach the end the loop condition had not seen yet.
                // @phpstan-ignore if.alwaysFalse
                if ($stream->eof()) {
                    break;
                }
                $this->logRejection($request, 'body_read');
                throw new HttpException(
                    'Invalid request',
                    StatusCode::BAD_REQUEST,
                );
            }
            $contents .= $chunk;
        }

        if (strlen($contents) > self::MAX_BODY_BYTES || !$stream->eof()) {
            $this->logRejection($request, 'body_size');
            throw new HttpException(
                'Webhook payload is too large.',
                StatusCode::PAYLOAD_TOO_LARGE,
            );
        }

        return $contents;
    }

    /**
     * @throws LibraryItemNotFoundException
     */
    private function readLibraryItem(
        ReadLibraryItemCommand $command,
    ): AbstractLibraryItemEntity {
        /** @var AbstractLibraryItemEntity */
        return $this->dispatcher->dispatch($command);
    }

    private function logRejection(
        ServerRequestInterface $request,
        string $reason,
    ): void {
        $this->logger?->warning('Fal webhook rejected', [
            'provider' => 'falai',
            'reason' => $reason,
            'item_digest' => hash(
                'sha256',
                (string) $request->getAttribute('id'),
            ),
        ]);
    }
}
