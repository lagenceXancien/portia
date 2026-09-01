<?php

declare(strict_types=1);

namespace Import\Domain\Services;

use Ai\Domain\Entities\ConversationEntity;
use File\Domain\Entities\FileEntity;
use Generator;
use Import\Domain\Entities\ImportJobEntity;

/**
 * Interface for conversation migration adapters.
 *
 * Implementations of this interface are responsible for parsing
 * conversation export files from different AI providers (ChatGPT, Claude, Grok)
 * and converting them into ConversationEntity objects.
 */
interface MigrationAdapterInterface
{
    /**
     * Get a human-readable name for this adapter.
     */
    public function getName(): string;

    /**
     * Get a description of what this adapter imports.
     */
    public function getDescription(): string;

    /**
     * Check if this adapter can handle the given file.
     *
     * @param FileEntity $file The uploaded ZIP file
     * @return bool True if this adapter can parse the file
     */
    public function supports(FileEntity $file): bool;

    /**
     * Prepare an import job for resumable processing.
     */
    public function prepare(ImportJobEntity $job): void;

    /**
     * Parse the export file and yield conversation entities.
     *
     * @param ImportJobEntity $job The import job context
     * @param int $offset Number of source conversations already processed
     * @param int|null $limit Maximum number of source conversations to parse
     * @return Generator<ConversationEntity|string|null> Yields conversation entities or skip reasons/null for skipped source conversations
     */
    public function parse(
        ImportJobEntity $job,
        int $offset = 0,
        ?int $limit = null
    ): Generator;

    /**
     * Clean up temporary files created while processing an import job.
     */
    public function cleanup(ImportJobEntity $job): void;

    /**
     * Count the total number of conversations in the file.
     *
     * @param FileEntity $file The uploaded ZIP file
     * @return int Total number of conversations
     */
    public function count(FileEntity $file): int;
}
