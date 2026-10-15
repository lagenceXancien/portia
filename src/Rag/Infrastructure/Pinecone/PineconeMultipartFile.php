<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

final readonly class PineconeMultipartFile
{
    /** @param array<string,bool|float|int|string|list<string>> $metadata */
    public function __construct(
        public string $privatePath,
        public string $safeFilename,
        public array $metadata,
    ) {
    }

    /** @return array{file:string,filename:string,metadata:string} */
    public function __debugInfo(): array
    {
        return ['file' => '[redacted]', 'filename' => '[redacted]', 'metadata' => '[redacted]'];
    }
}
