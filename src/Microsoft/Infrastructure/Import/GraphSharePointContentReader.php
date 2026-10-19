<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Import;

use DomainException;
use Microsoft\Application\Graph\GraphAccessTokenProviderInterface;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Import\SharePointContentDownload;
use Microsoft\Application\Import\SharePointContentReaderInterface;
use Microsoft\Application\Import\SharePointImportRetryableException;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Infrastructure\Graph\GraphUrlPolicy;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

final class GraphSharePointContentReader implements SharePointContentReaderInterface
{
    public function __construct(
        private HttpClientInterface $http,
        private GraphAccessTokenProviderInterface $tokens,
        private GraphCapabilityGateInterface $gate,
        private SharePointBrowserInterface $browser,
        private GraphUrlPolicy $urls,
        private SharePointDownloadUrlPolicy $downloadUrls,
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function download(
        GraphSecurityContext $context,
        SharePointBindingEntity $binding,
        string $itemId,
        ?string $expectedEtag,
        int $maxBytes,
    ): SharePointContentDownload {
        if (
            !in_array($context->mode, [GraphAccessMode::DELEGATED, GraphAccessMode::SERVICE], true)
            || !$binding->getWorkspace()->getId()->equals($context->workspaceId)
            || $maxBytes < 1
        ) {
            throw new DomainException('SharePoint content request is unavailable.');
        }
        $this->gate->assertAllowed($context, GraphCapability::IMPORT);
        $item = $this->browser->itemWithinRoot($context, $binding->getDrive(), $itemId, $binding->getFolderItemId());
        if ($item->folder || ($expectedEtag !== null && !hash_equals($expectedEtag, (string) $item->etag))) {
            throw new DomainException('SharePoint source changed before download.');
        }

        $contentUrl = $this->urls->resolve(
            '/v1.0/drives/' . rawurlencode($binding->getDrive()->getDriveId())
                . '/items/' . rawurlencode($itemId) . '/content',
        );
        try {
            $response = $this->tokens->tokenFor($context)->use(fn(string $token) => $this->http->request('GET', $contentUrl, [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'timeout' => 10,
                'max_duration' => 120,
                'max_redirects' => 0,
            ]));
            $status = $response->getStatusCode();
            if ($this->isRetryableStatus($status)) {
                throw new SharePointImportRetryableException(
                    $status === 429 ? 'GRAPH_THROTTLED' : 'GRAPH_UNAVAILABLE',
                    $this->retryAfterSeconds($response->getHeaders(false)),
                );
            }
            if ($status !== 302) {
                throw new DomainException('SharePoint content endpoint did not provide a download target.');
            }
            $headers = $response->getHeaders(false);
        } catch (TransportExceptionInterface $error) {
            throw new SharePointImportRetryableException('GRAPH_UNAVAILABLE', previous: $error);
        }
        $location = $headers['location'][0] ?? null;
        if (!is_string($location)) {
            throw new DomainException('SharePoint download target is unavailable.');
        }
        $this->downloadUrls->assertAllowed($location, $binding->getSite()->getHostname());

        $path = $this->files()->temporaryFile('avatawork-sp-');
        if (!is_string($path)) {
            throw new DomainException('Private import quarantine is unavailable.');
        }
        $handle = fopen($path, 'w+b');
        if (!is_resource($handle)) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            throw new DomainException('Private import quarantine is unavailable.');
        }
        $completed = false;
        try {
            $download = $this->http->request('GET', $location, [
                'timeout' => 10,
                'max_duration' => 120,
                'max_redirects' => 0,
            ]);
            $status = $download->getStatusCode();
            if ($this->isRetryableStatus($status)) {
                throw new SharePointImportRetryableException(
                    $status === 429 ? 'GRAPH_THROTTLED' : 'GRAPH_UNAVAILABLE',
                    $this->retryAfterSeconds($download->getHeaders(false)),
                );
            }
            if ($status !== 200) {
                throw new DomainException('SharePoint download failed.');
            }
            $hash = hash_init('sha256');
            $bytes = 0;
            foreach ($this->http->stream($download) as $chunk) {
                if ($chunk->isTimeout()) {
                    throw new SharePointImportRetryableException('GRAPH_TIMEOUT');
                }
                $contents = $chunk->getContent();
                $bytes += strlen($contents);
                if ($bytes > $maxBytes) {
                    throw new DomainException('SharePoint file exceeds the import limit.');
                }
                hash_update($hash, $contents);
                if (fwrite($handle, $contents) !== strlen($contents)) {
                    throw new DomainException('Private import quarantine write failed.');
                }
            }
            fflush($handle);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
            if (!is_string($mime) || $mime === '') {
                throw new DomainException('Imported file MIME type is unavailable.');
            }

            $completed = true;
            return new SharePointContentDownload($path, $bytes, hash_final($hash), $mime);
        } catch (Throwable $error) {
            if ($error instanceof TransportExceptionInterface) {
                throw new SharePointImportRetryableException('GRAPH_UNAVAILABLE', previous: $error);
            }
            throw $error;
        } finally {
            fclose($handle);
            if (!$completed) {
                // Windows cannot unlink the quarantine while its handle is open.
                $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            }
        }
    }

    private function isRetryableStatus(int $status): bool
    {
        return $status === 429 || in_array($status, [500, 502, 503, 504], true);
    }

    /** @param array<string,list<string>> $headers */
    private function retryAfterSeconds(array $headers): ?int
    {
        $value = $headers['retry-after'][0] ?? null;
        if (!is_string($value)) {
            return null;
        }
        if (ctype_digit(trim($value))) {
            return min(900, (int) trim($value));
        }
        $timestamp = strtotime($value);
        return $timestamp === false ? null : min(900, max(0, $timestamp - time()));
    }
}
