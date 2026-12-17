<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Application\Commands\CreateConversationCommand;
use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Title;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Http\AfterResponse;
use Throwable;

/**
 * Starts a linked conversation (16/12): a child of the conversation the
 * request was made in, filed in the same project, which answers its brief on
 * the server once the response has left — so it goes on whatever the page
 * does next. The child carries its mother's id in its meta.
 */
class LinkedConversationStarter
{
    /** Meta key on the child: the mother conversation's id. */
    public const PARENT_META = 'parent_conversation';

    public function __construct(
        private Dispatcher $dispatcher,
        private AfterResponse $after,
        private ?GenerationRunService $runs = null,
    ) {
    }

    public function start(
        ConversationEntity $mother,
        string $title,
        string $brief,
        string $model,
    ): ConversationEntity {
        /** @var ConversationEntity $child */
        $child = $this->dispatcher->dispatch(
            new CreateConversationCommand($mother->getWorkspace(), $mother->getUser())
        );
        $child->setTitle(new Title($title !== '' ? $title : null));
        $child->setWorkFolder($mother->getWorkFolder());
        $child->addMeta(self::PARENT_META, (string) $mother->getId());
        $child->setState(State::PROCESSING);

        $this->after->defer(fn () => $this->answer($child, $brief, $model));

        return $child;
    }

    private function answer(ConversationEntity $child, string $brief, string $model): void
    {
        $cmd = new GenerateMessageCommand($child->getWorkspace(), $child->getUser(), $child, $model);
        $cmd->setPrompt($brief);
        $this->attachRun($cmd, $child);

        $stream = $this->dispatcher->dispatch($cmd);
        while ($stream->valid()) {
            $stream->next();
        }
    }

    /** The same single-flight run a message sent from the page gets; without one the reply still goes ahead. */
    private function attachRun(GenerateMessageCommand $cmd, ConversationEntity $child): void
    {
        $key = Uuid::uuid7()->toString();
        $cmd->idempotencyKey = $key;

        try {
            $run = $this->runs?->start($child, $child->getWorkspace(), $child->getUser(), $key);
        } catch (Throwable) {
            return;
        }

        if ($run !== null) {
            $cmd->setGenerationRun($run->id, $key, $run->status, $run->messageId);
        }
    }
}
