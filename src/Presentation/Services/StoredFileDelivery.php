<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\AccessControls\StoredFileAccessControl;
use Shared\Infrastructure\FileSystem\Adapters\S3CdnAdapter;
use Shared\Infrastructure\FileSystem\Adapters\SignedUrlAdapterInterface;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\StoredFileUrlSigner;
use User\Domain\Entities\UserEntity;

/**
 * Turns a request for a stored file into the storage URL the caller is sent
 * to, or into nothing when the file does not exist or may not be read
 * (US-072). A refusal and a missing file are not distinguished.
 */
class StoredFileDelivery
{
    /** Same list as the web server rules: never displayed, only downloaded. */
    private const ACTIVE_CONTENT = '/\.(php\d*|phps|phtml|phar|cgi|pl|py|sh|shtml|html?|xhtml|svgz?|xml|js|mjs|cjs)$/i';

    public function __construct(
        private CdnAdapterCollectionInterface $adapters,
        private ObjectStorageConfiguration $storage,
        private StoredFileUrlSigner $signer,
        private StoredFileAccessControl $access,
    ) {
    }

    /** Validity in seconds of the URL returned by storageUrl(). */
    public function validity(): int
    {
        return $this->storage->signedUrlTtl;
    }

    /**
     * @param string $path Path of the request below /uploads/
     * @param array<string, mixed> $query Query parameters of the request
     */
    public function storageUrl(string $path, array $query, ?UserEntity $user): ?string
    {
        $key = $this->objectKey($path);
        if ($key === null || !$this->storage->usesObjectStorage()) {
            return null;
        }

        if (!$this->signer->accepts($key, $query) && !$this->access->canRead($user, $key)) {
            return null;
        }

        $adapter = $this->adapters->get(S3CdnAdapter::LOOKUP_KEY);
        if (!$adapter instanceof SignedUrlAdapterInterface || !$adapter->fileExists($key)) {
            return null;
        }

        return $adapter->storageUrl(
            $key,
            $this->storage->signedUrlTtl,
            preg_match(self::ACTIVE_CONTENT, $key) === 1 ? 'attachment' : 'inline',
        );
    }

    /** Object key, or null when the path is not one. */
    private function objectKey(string $path): ?string
    {
        $path = trim(rawurldecode($path), '/');
        $unsafe = $path === ''
            || strlen($path) > 512
            || str_contains($path, '\\')
            || str_contains($path, "\0")
            || preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1;

        return $unsafe ? null : (string) preg_replace('#/+#', '/', $path);
    }
}
