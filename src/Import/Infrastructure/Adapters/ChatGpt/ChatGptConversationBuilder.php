<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Meta;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Import\Domain\Entities\ImportJobEntity;

/**
 * Recreates an exported conversation as a conversation of the Chat: same
 * title, messages in order with their original dates, chained so that the
 * conversation can go on in Portia, files of the export attached to their
 * message. The messages carry the default chat model, which the composer
 * shows when the conversation is reopened.
 */
final class ChatGptConversationBuilder
{
    public const FALLBACK_MODEL = 'gpt-4.1-mini';

    public function __construct(
        private ChatGptAttachmentStore $attachments,
        #[Inject('option.features.chat.default_model')]
        private mixed $defaultModel = null,
    ) {
    }

    public function build(ImportedConversation $source, ImportJobEntity $job, string $directory): ConversationEntity
    {
        $conversation = new ConversationEntity($job->getWorkspace(), $job->getUser());
        $conversation->setTitle(new Title($source->title !== '' ? $source->title : 'Imported conversation'));
        $conversation->setMeta(new Meta([
            '_original_id' => $source->originalId,
            'chatgpt' => [
                'url' => $source->url,
                'exported_at' => $source->exportedAt?->format(DATE_ATOM),
            ],
        ]));
        $conversation->setOriginalDates($source->firstMessageAt(), $source->lastMessageAt());

        $model = new Model($this->model());
        $parent = null;
        foreach ($source->messages as $message) {
            $parent = $this->append($conversation, $job, $message, $model, $parent);
            foreach ($this->attachments->filesOf($message, $job, $source->originalId, $directory) as $file) {
                $parent->addFile($file);
            }
            $parent->setCreatedAt($message->sentAt);
        }

        return $conversation;
    }

    private function append(
        ConversationEntity $conversation,
        ImportJobEntity $job,
        ImportedMessage $message,
        Model $model,
        ?MessageEntity $parent,
    ): MessageEntity {
        // The reader guarantees that the first message is the user's, so an
        // assistant message always has a parent.
        if ($message->role === ImportedMessage::USER || $parent === null) {
            return MessageEntity::userMessage(
                $conversation,
                new Content($message->text),
                $job->getUser(),
                $model,
                new CreditCount(0),
                $parent,
            );
        }

        return MessageEntity::assistantMessage(
            $conversation,
            new Content($message->text),
            $parent,
            new CreditCount(0),
            $model,
        );
    }

    private function model(): string
    {
        return is_string($this->defaultModel) && trim($this->defaultModel) !== ''
            ? trim($this->defaultModel)
            : self::FALLBACK_MODEL;
    }
}
