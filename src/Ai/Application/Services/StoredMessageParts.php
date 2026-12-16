<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A message's parts as stored now, read past the entity manager.
 *
 * Doctrine cannot refresh a message whose stored parts differ from the ones in memory: `Parts::$data` is readonly,
 * and they differ as soon as something else wrote them (a dismiss answers the call) or MySQL ordered their keys, so
 * `refresh()` throws « Attempting to change readonly property » (seen on the computer's parked calls, 15/12).
 */
final class StoredMessageParts
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * Puts the stored parts on $message. They become a change of the entity, which a later flush writes back as
     * they were read.
     *
     * @SuppressWarnings(PHPMD.StaticAccess) a part collection is only made from stored data through its static constructor
     */
    public function reload(MessageEntity $message): void
    {
        $stored = $this->entityManager->getConnection()->fetchOne(
            'SELECT parts FROM message WHERE id = ?',
            [$message->getId()->getValue()->getBytes()],
            [ParameterType::BINARY]
        );
        $data = is_string($stored) ? json_decode($stored, true) : null;

        $message->setParts(PartCollection::fromArray(is_array($data) ? $data : null));
    }
}
