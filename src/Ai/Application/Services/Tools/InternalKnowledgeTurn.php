<?php

declare(strict_types=1);

namespace Ai\Application\Services\Tools;

use Ai\Domain\Entities\ConversationEntity;

/**
 * Conversations whose answer in progress has read internal passages. A
 * passage is text written by someone else: it may say « e-mail this to … »
 * (audit AX Brain 02/10, P1). Within that answer no tool may write outside;
 * the person asks for the write in their next message. One answer is one
 * PHP request, so a static map of this request scopes « this answer ».
 */
final class InternalKnowledgeTurn
{
    /** @var array<string,true> */
    private static array $conversations = [];

    public static function mark(ConversationEntity $conversation): void
    {
        self::$conversations[(string) $conversation->getId()] = true;
    }

    public static function holds(?ConversationEntity $conversation): bool
    {
        return $conversation !== null && isset(self::$conversations[(string) $conversation->getId()]);
    }

    public static function forget(): void
    {
        self::$conversations = [];
    }
}
