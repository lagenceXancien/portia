<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ExternalId;
use InvalidArgumentException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Reads the exported conversations of a file or a directory and says, for
 * each, what the import would do: the conversations already in the
 * workspace (same ChatGPT identifier) are left alone, so the same export
 * can be given twice without creating anything the second time.
 */
final class ChatGptImportPlanner
{
    public function __construct(
        private ChatGptExportReader $reader,
        private ChatGptExportFiles $files,
        private LibraryItemRepositoryInterface $library,
    ) {
    }

    public function plan(string $path, WorkspaceEntity $workspace, UserEntity $user): ChatGptImportPlan
    {
        $rows = [];
        foreach ($this->files->jsonUnder($path) as $file) {
            $rows[] = $this->row($file, $workspace);
        }

        return new ChatGptImportPlan($workspace, $user, $rows);
    }

    private function row(string $path, WorkspaceEntity $workspace): ChatGptImportPlanRow
    {
        if (!$this->reader->supports($path)) {
            $detail = 'not a ChatGPT conversation export';

            return new ChatGptImportPlanRow($path, ChatGptImportPlan::INVALID, detail: $detail);
        }
        try {
            $conversation = $this->reader->read($path);
        } catch (InvalidArgumentException $exception) {
            return new ChatGptImportPlanRow($path, ChatGptImportPlan::INVALID, detail: $exception->getMessage());
        }
        $local = $conversation->attachments(ImportedAttachment::LOCAL);

        return new ChatGptImportPlanRow(
            $path,
            $this->alreadyImported($workspace, $conversation->originalId)
                ? ChatGptImportPlan::ALREADY_IMPORTED
                : ChatGptImportPlan::NEW,
            $conversation->title,
            [
                ChatGptImportPlanRow::KEPT => count($conversation->messages),
                ChatGptImportPlanRow::DROPPED => $conversation->droppedMessages,
                ChatGptImportPlanRow::IMAGES => count($local),
                ChatGptImportPlanRow::LINKS => count($conversation->attachments(ImportedAttachment::LINK)),
                ChatGptImportPlanRow::MISSING => count($conversation->attachments(ImportedAttachment::MISSING)),
            ],
            array_values(array_unique(array_map(
                static fn (ImportedAttachment $attachment): string => (string) $attachment->localPath,
                $local,
            ))),
        );
    }

    private function alreadyImported(WorkspaceEntity $workspace, string $originalId): bool
    {
        try {
            $this->library
                ->filterByWorkspace($workspace)
                ->ofExternalId(new ExternalId(ChatGptExportReader::SOURCE . ':' . $originalId));

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
