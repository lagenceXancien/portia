<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\TranscriptionContentContextBuilder;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The whole transcript of a meeting, for the chat beside its report (01/11).
 * On demand: a long meeting would not fit the context sent with each message.
 */
class MeetingTranscript extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'meeting_transcript';

    /** On the report's conversation: the meeting it belongs to. */
    public const META = 'meeting_id';

    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
        private LibraryItemAccessControl $access,
        private TranscriptionContentContextBuilder $context,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Reads the whole transcript of the meeting, line by line with times and speakers.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'from_minute' => [
                    'type' => 'integer',
                    'description' => 'Where to start reading. A long transcript comes back cut: call again from the last time received.',
                ],
            ],
        ];
    }

    #[Override]
    public function getSystemInstructions(?\Ai\Domain\Entities\MessageEntity $message = null): ?string
    {
        return 'The linked document is the report of a meeting. Answer from the report; call '
            . self::LOOKUP_KEY . ' when the question needs what was said exactly, or a detail the report leaves out. '
            . 'Give the times of the passages you rely on, as [12:34]. Answer in the language of the question.';
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        unset($assistant);

        $id = $conversation->getMeta(self::META);

        try {
            $meeting = is_string($id) ? $this->libraryItems->ofId(new Id($id)) : null;
        } catch (LibraryItemNotFoundException) {
            $meeting = null;
        }

        if (
            !$meeting instanceof TranscriptionEntity
            || !$this->access->isGranted(Permission::LIBRARY_ITEM_READ, $user, $meeting)
        ) {
            return new CallResponse('{"error":"The meeting could not be found."}', new CreditCount(0));
        }

        // By tens of minutes: a result is clipped at 60 000 characters, about 45 minutes of talk.
        $from = (int) floor(max(0, (int) ($params['from_minute'] ?? 0)) / 10);

        return new CallResponse(
            implode(PHP_EOL, array_slice($this->context->slices($meeting), $from)) ?: $meeting->getContent()->text,
            new CreditCount(0)
        );
    }
}
