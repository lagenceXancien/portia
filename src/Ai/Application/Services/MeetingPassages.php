<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * The markers and comments on the passages of a meeting (02/11), kept with those
 * of the recording in `meta.markers`. Each write locks the meeting: two people
 * marking at once must not lose one another's work.
 */
class MeetingPassages
{
    public const TYPES = ['decision', 'action', 'important', 'comment'];

    private const META = 'markers';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** @return list<array<string,mixed>> */
    public function forMeeting(TranscriptionEntity $meeting): array
    {
        $raw = $meeting->getMeta(self::META);
        $markers = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($markers) ? array_values($markers) : [];
    }

    /** @return list<array<string,mixed>> */
    public function add(
        TranscriptionEntity $meeting,
        UserEntity $author,
        string $type,
        float $moment,
        string $text,
    ): array {
        return $this->change($meeting, static function (array $markers) use ($author, $type, $moment, $text): array {
            $markers[] = [
                'id' => (string) new Id(),
                't' => $moment,
                'type' => $type,
                'text' => $text,
                'author_id' => (string) $author->getId(),
                'author' => trim($author->getFirstName()->value . ' ' . $author->getLastName()->value),
                'created_at' => time(),
            ];

            return $markers;
        });
    }

    /** @return list<array<string,mixed>> */
    public function remove(TranscriptionEntity $meeting, string $passage): array
    {
        return $this->change($meeting, static fn (array $markers): array => array_values(array_filter(
            $markers,
            static fn (array $marker): bool => ($marker['id'] ?? null) !== $passage,
        )));
    }

    /** @return list<array<string,mixed>> */
    private function change(TranscriptionEntity $meeting, callable $edit): array
    {
        return $this->entityManager->wrapInTransaction(function () use ($meeting, $edit): array {
            $this->entityManager->lock($meeting, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($meeting);
            $markers = $edit($this->forMeeting($meeting));
            $meeting->addMeta(self::META, $markers);

            return $markers;
        });
    }
}
