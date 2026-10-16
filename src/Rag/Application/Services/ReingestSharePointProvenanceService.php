<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use DomainException;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

/** Reuses an explicitly imported, locally stored SharePoint source without rereading SharePoint. */
final readonly class ReingestSharePointProvenanceService
{
    public function __construct(
        private PrivateStorageInterface $storage,
        private DocumentReader $reader,
        private ManagedRagIngestionService $managedRag,
        private SafeFileRemover $files = new SafeFileRemover(),
    ) {
    }

    public function ingest(SharePointDocumentProvenanceEntity $provenance): ?RagRemoteDocumentEntity
    {
        $legacyUnit = $provenance->getDataUnit();
        if ($legacyUnit === null) {
            throw new DomainException(
                'This SharePoint source has no local copy. Synchronize its SharePoint source to index it again.'
            );
        }
        $file = $legacyUnit->getFile();
        if ($file->getStorage()->value !== PrivateStorageInterface::LOOKUP_KEY) {
            throw new DomainException('The local SharePoint source is unavailable for secure indexing.');
        }
        $extension = $file->getExtension();
        if ($extension === '') {
            throw new DomainException('The local SharePoint source has no supported extension.');
        }
        $temporary = $this->files->temporaryFile('avw-rag-existing-');
        if ($temporary === false) {
            throw new DomainException('Unable to prepare the local SharePoint source.');
        }
        try {
            $input = $this->storage->readStream($file->getObjectKey()->value);
            if (!is_resource($input)) {
                throw new DomainException('The local SharePoint source cannot be read.');
            }
            $output = fopen($temporary, 'wb');
            if (!is_resource($output)) {
                fclose($input);
                throw new DomainException('Unable to prepare the local SharePoint source.');
            }
            try {
                if (stream_copy_to_stream($input, $output) === false) {
                    throw new DomainException('The local SharePoint source cannot be copied securely.');
                }
            } finally {
                fclose($input);
                fclose($output);
            }
            $contents = file_get_contents($temporary);
            if (!is_string($contents)) {
                throw new DomainException('The local SharePoint source cannot be read.');
            }
            $text = $this->reader->read($contents, $extension);
            if (!is_string($text) || trim($text) === '') {
                throw new DomainException('The local SharePoint source has no supported extractable content.');
            }
            $name = $provenance->getSourceName();
            if ($name === '') {
                $name = 'sharepoint-source.' . $extension;
            }
            return $this->managedRag->ingest(
                $provenance,
                $temporary,
                $name,
                $text,
                force: true,
            );
        } finally {
            if (is_file($temporary)) {
                $this->files->removeFile($temporary, FileRemovalPurpose::TEMPORARY);
            }
        }
    }
}
