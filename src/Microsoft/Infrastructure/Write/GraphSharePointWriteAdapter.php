<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Write;

use DateTimeImmutable;
use DomainException;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphAccessTokenProviderInterface;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\GraphUnknownOutcomeException;
use Microsoft\Application\Write\SharePointWriteAdapterInterface;
use Microsoft\Application\Write\SharePointWriteResult;
use Microsoft\Application\Write\SharePointUploadSessionVaultInterface;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Microsoft\Domain\ValueObjects\SharePointWriteConflict;
use Microsoft\Infrastructure\Graph\GraphUrlPolicy;
use Microsoft\Infrastructure\Graph\GraphDelayInterface;
use Microsoft\Infrastructure\Graph\GraphJitterInterface;
use Microsoft\Infrastructure\Import\SharePointDownloadUrlPolicy;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class GraphSharePointWriteAdapter implements SharePointWriteAdapterInterface
{
    private const SIMPLE_UPLOAD_MAX = 10485760;
    private const CHUNK_SIZE = 5242880;

    public function __construct(
        private GraphClientInterface $graph,
        private GraphCapabilityGateInterface $gate,
        private GraphAccessTokenProviderInterface $tokens,
        private HttpClientInterface $http,
        private GraphUrlPolicy $urls,
        private SharePointDownloadUrlPolicy $uploadUrls,
        private SharePointUrlPolicy $sharePointUrls,
        private SharePointUploadSessionVaultInterface $uploadSessions,
        private GraphDelayInterface $delay,
        private GraphJitterInterface $jitter,
        private EntityManagerInterface $em,
    ) {
    }

    public function createFolder(
        GraphSecurityContext $context,
        SharePointBindingEntity $binding,
        string $parentItemId,
        string $name,
        string $idempotencyKey,
    ): SharePointWriteResult {
        $body = json_encode([
            'name' => $name,
            'folder' => new \stdClass(),
            '@microsoft.graph.conflictBehavior' => 'fail',
        ], JSON_THROW_ON_ERROR);
        $response = $this->graph->request($context, GraphCapability::WRITE, new GraphRequest(
            'POST',
            '/v1.0/drives/' . rawurlencode($binding->getDrive()->getDriveId())
                . '/items/' . rawurlencode($parentItemId) . '/children',
            $body,
            ['Content-Type' => 'application/json'],
        ));
        return $this->result($response->json());
    }

    public function upload(
        GraphSecurityContext $context,
        SharePointWriteOperationEntity $operation,
        mixed $stream,
        callable $checkpoint,
        SharePointWriteConflict $onConflict = SharePointWriteConflict::FAIL,
    ): SharePointWriteResult {
        if (!is_resource($stream)) {
            throw new DomainException('SharePoint upload source is unavailable.');
        }
        return $operation->getSourceSize() <= self::SIMPLE_UPLOAD_MAX
            ? $this->simpleUpload($context, $operation, $stream, $checkpoint, $onConflict)
            : $this->sessionUpload($context, $operation, $stream, $checkpoint, $onConflict);
    }

    public function cancel(SharePointWriteOperationEntity $operation): void
    {
        if ($operation->encryptedUploadSession() === null) {
            return;
        }
        try {
            $this->uploadSessions->retrieveForUse($operation->getWorkspace()->getId(), $operation)->use(
                function (string $uploadUrl) use ($operation): void {
                    $this->uploadUrls->assertAllowed($uploadUrl, $operation->getBinding()->getSite()->getHostname());
                    try {
                        $response = $this->http->request('DELETE', $uploadUrl, [
                            'timeout' => 10,
                            'max_duration' => 30,
                            'max_redirects' => 0,
                        ]);
                        $status = $response->getStatusCode();
                        if (($status < 200 || $status >= 300) && $status !== 404) {
                            throw new GraphClientException(
                                'GRAPH_REQUEST_FAILED',
                                'Microsoft Graph rejected the upload session cancellation.',
                                $status,
                            );
                        }
                    } catch (TransportExceptionInterface) {
                        // Local cancellation remains authoritative even if Microsoft is unreachable;
                        // the pre-authenticated URL is destroyed and expires server-side.
                    }
                },
            );
        } finally {
            $this->uploadSessions->destroy($operation->getWorkspace()->getId(), $operation);
            $this->em->flush();
        }
    }

    /** @param resource $stream */
    private function simpleUpload(
        GraphSecurityContext $context,
        SharePointWriteOperationEntity $operation,
        mixed $stream,
        callable $checkpoint,
        SharePointWriteConflict $onConflict,
    ): SharePointWriteResult {
        $checkpoint();
        $this->gate->assertAllowed($context, GraphCapability::WRITE);
        $contents = stream_get_contents($stream, self::SIMPLE_UPLOAD_MAX + 1);
        if (!is_string($contents) || strlen($contents) !== $operation->getSourceSize()) {
            throw new DomainException('SharePoint upload source size changed.');
        }
        // Without If-None-Match, Graph keeps the name and makes the content a new version.
        $headers = ['Content-Type' => $operation->getSourceMime() ?? 'application/octet-stream'];
        if ($onConflict === SharePointWriteConflict::FAIL) {
            $headers['If-None-Match'] = '*';
        }
        try {
            $response = $this->tokens->tokenFor($context)->use(fn(string $token) => $this->http->request(
                'PUT',
                $this->contentUrl($operation),
                [
                    'headers' => ['Authorization' => 'Bearer ' . $token] + $headers,
                    'body' => $contents,
                    'timeout' => 10,
                    'max_duration' => 120,
                    'max_redirects' => 0,
                ],
            ));
            $status = $response->getStatusCode();
            if (in_array($status, [409, 412], true)) {
                throw new GraphClientException('GRAPH_CONFLICT', 'The SharePoint target name already exists.', $status);
            }
            if ($status < 200 || $status >= 300) {
                throw new GraphClientException('GRAPH_REQUEST_FAILED', 'Microsoft Graph rejected the upload.', $status);
            }
            $operation->recordChunk(strlen($contents));
            return $this->result($response->toArray(false));
        } catch (TransportExceptionInterface $error) {
            throw new GraphUnknownOutcomeException();
        } finally {
            sodium_memzero($contents);
        }
    }

    /** @param resource $stream */
    private function sessionUpload(
        GraphSecurityContext $context,
        SharePointWriteOperationEntity $operation,
        mixed $stream,
        callable $checkpoint,
        SharePointWriteConflict $onConflict,
    ): SharePointWriteResult {
        $checkpoint();
        if ($operation->encryptedUploadSession() === null) {
            $body = json_encode(['item' => [
                '@microsoft.graph.conflictBehavior' => $onConflict->value,
                'name' => $operation->getTargetName(),
            ]], JSON_THROW_ON_ERROR);
            $session = $this->graph->request($context, GraphCapability::WRITE, new GraphRequest(
                'POST',
                '/v1.0/drives/' . rawurlencode($operation->getBinding()->getDrive()->getDriveId())
                    . '/items/' . rawurlencode($operation->getParentItemId()) . ':/' . rawurlencode($operation->getTargetName())
                    . ':/createUploadSession',
                $body,
                ['Content-Type' => 'application/json'],
            ))->json();
            $uploadUrl = $session['uploadUrl'] ?? null;
            $expiration = $session['expirationDateTime'] ?? null;
            if (!is_string($uploadUrl) || !is_string($expiration)) {
                throw new DomainException('SharePoint upload session is invalid.');
            }
            $this->uploadUrls->assertAllowed($uploadUrl, $operation->getBinding()->getSite()->getHostname());
            $this->uploadSessions->store($operation, $uploadUrl, new DateTimeImmutable($expiration));
            $this->em->flush();
        }

        return $this->uploadSessions->retrieveForUse($context->workspaceId, $operation)->use(
            fn(string $uploadUrl) => $this->uploadChunks(
                $context,
                $operation,
                $stream,
                $checkpoint,
                $uploadUrl,
            ),
        );
    }

    /** @param resource $stream */
    private function uploadChunks(
        GraphSecurityContext $context,
        SharePointWriteOperationEntity $operation,
        mixed $stream,
        callable $checkpoint,
        string $uploadUrl,
    ): SharePointWriteResult {
        $this->uploadUrls->assertAllowed($uploadUrl, $operation->getBinding()->getSite()->getHostname());
        $offset = $this->remoteOffset($uploadUrl, $operation);
        if (!$this->seek($stream, $offset)) {
            throw new DomainException('SharePoint upload source cannot be resumed.');
        }
        $operation->synchronizeUploadedBytes($offset);
        $this->em->flush();
        try {
            while ($offset < $operation->getSourceSize()) {
                $checkpoint();
                $this->gate->assertAllowed($context, GraphCapability::WRITE);
                $chunk = fread($stream, self::CHUNK_SIZE);
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                $end = $offset + strlen($chunk) - 1;
                $response = $this->sendChunk($uploadUrl, $chunk, $offset, $end, $operation->getSourceSize());
                $status = $response->getStatusCode();
                if (in_array($status, [409, 412], true)) {
                    throw new GraphClientException('GRAPH_CONFLICT', 'The SharePoint target name already exists.', $status);
                }
                if ($status === 202) {
                    $operation->recordChunk(strlen($chunk));
                    $offset = $end + 1;
                    $this->em->flush();
                    sodium_memzero($chunk);
                    continue;
                }
                if ($status >= 200 && $status < 300 && $end + 1 === $operation->getSourceSize()) {
                    $operation->recordChunk(strlen($chunk));
                    $this->uploadSessions->destroy($context->workspaceId, $operation);
                    $this->em->flush();
                    sodium_memzero($chunk);
                    return $this->result($response->toArray(false));
                }
                throw new GraphClientException('GRAPH_REQUEST_FAILED', 'Microsoft Graph rejected an upload chunk.', $status);
            }
        } catch (TransportExceptionInterface $error) {
            throw new GraphUnknownOutcomeException();
        } finally {
            if (isset($chunk) && is_string($chunk) && $chunk !== '') {
                sodium_memzero($chunk);
            }
        }
        throw new GraphUnknownOutcomeException();
    }

    private function remoteOffset(string $uploadUrl, SharePointWriteOperationEntity $operation): int
    {
        try {
            $response = $this->http->request('GET', $uploadUrl, [
                'timeout' => 10,
                'max_duration' => 30,
                'max_redirects' => 0,
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new GraphUnknownOutcomeException();
            }
            $ranges = $response->toArray(false)['nextExpectedRanges'] ?? null;
            if (
                !is_array($ranges) || !is_string($ranges[0] ?? null)
                || preg_match('/^(\d+)-/', $ranges[0], $matches) !== 1
            ) {
                throw new GraphUnknownOutcomeException();
            }
            $offset = (int) $matches[1];
            if ($offset < 0 || $offset > $operation->getSourceSize()) {
                throw new GraphUnknownOutcomeException();
            }
            return $offset;
        } catch (TransportExceptionInterface) {
            throw new GraphUnknownOutcomeException();
        }
    }

    private function sendChunk(string $uploadUrl, string $chunk, int $offset, int $end, int $total): ResponseInterface
    {
        $attempt = 0;
        while (true) {
            try {
                $response = $this->http->request('PUT', $uploadUrl, [
                    'headers' => [
                        'Content-Length' => (string) strlen($chunk),
                        'Content-Range' => sprintf('bytes %d-%d/%d', $offset, $end, $total),
                    ],
                    'body' => $chunk,
                    'timeout' => 10,
                    'max_duration' => 180,
                    'max_redirects' => 0,
                ]);
                $status = $response->getStatusCode();
                if (!in_array($status, [429, 503, 504], true) || $attempt >= 3) {
                    return $response;
                }
                $headers = $response->getHeaders(false);
                $retryAfter = isset($headers['retry-after'][0]) && ctype_digit($headers['retry-after'][0])
                    ? min(60, (int) $headers['retry-after'][0]) : 2 ** $attempt;
            } catch (TransportExceptionInterface) {
                // A chunk may have reached Microsoft. Never replay it blindly: keep the
                // encrypted session so a later RUNNING-operation recovery can query the
                // authoritative nextExpectedRanges offset first.
                throw new GraphUnknownOutcomeException();
            }
            $this->delay->waitMilliseconds(($retryAfter * 1000) + $this->jitter->milliseconds(250));
            $attempt++;
        }
    }

    /** @param resource $stream */
    private function seek(mixed $stream, int $offset): bool
    {
        if ($offset === 0) {
            return rewind($stream);
        }
        if (fseek($stream, $offset) === 0) {
            return true;
        }
        if (!rewind($stream)) {
            return false;
        }
        $remaining = $offset;
        while ($remaining > 0) {
            $discarded = fread($stream, min(1048576, $remaining));
            if (!is_string($discarded) || $discarded === '') {
                return false;
            }
            $remaining -= strlen($discarded);
        }
        return true;
    }

    private function contentUrl(SharePointWriteOperationEntity $operation): string
    {
        return $this->urls->resolve(
            '/v1.0/drives/' . rawurlencode($operation->getBinding()->getDrive()->getDriveId())
                . '/items/' . rawurlencode($operation->getParentItemId()) . ':/' . rawurlencode($operation->getTargetName())
                . ':/content',
        );
    }

    /** @param array<string,mixed> $payload */
    private function result(array $payload): SharePointWriteResult
    {
        $id = $payload['id'] ?? null;
        $webUrl = $payload['webUrl'] ?? null;
        if (!is_string($id) || !is_string($webUrl)) {
            throw new GraphUnknownOutcomeException();
        }
        return new SharePointWriteResult(
            $id,
            is_string($payload['eTag'] ?? null) ? $payload['eTag'] : null,
            $this->sharePointUrls->canonicalize($webUrl),
            (int) ($payload['size'] ?? 0),
            is_string($payload['lastModifiedDateTime'] ?? null) ? $payload['lastModifiedDateTime'] : null,
        );
    }
}
