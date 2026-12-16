<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\DismissQuestionsCommand;
use Ai\Application\Services\QuestionAnswerResolver;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;

class DismissQuestionsCommandHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private LibraryItemRepositoryInterface $repo,
        private QuestionAnswerResolver $resolver,
    ) {}

    /**
     * @throws LibraryItemNotFoundException
     */
    public function handle(DismissQuestionsCommand $cmd): MessageEntity
    {
        $conversation = $cmd->conversation instanceof ConversationEntity
            ? $cmd->conversation
            : $this->repo->ofId($cmd->conversation);

        if (!($conversation instanceof ConversationEntity)) {
            throw new LibraryItemNotFoundException(
                $cmd->conversation instanceof ConversationEntity
                    ? $cmd->conversation->getId() : $cmd->conversation
            );
        }

        // Recorded as a declined round rather than left pending: an unresolved
        // call has no output half, and every provider's history builder would
        // then either drop it or send the model a function_call it can never
        // see a result for.
        $message = $this->resolver->resolve(
            $conversation,
            $cmd->message,
            $cmd->answers ?? ['answers' => [], 'declined' => true]
        );

        // The turn is no longer waiting on anyone, so it stops being
        // AWAITING_INPUT. Nothing is generated — the user takes the next turn.
        $conversation->markCompleted();

        $this->em->flush();

        return $message;
    }
}
