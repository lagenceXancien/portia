<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\MeetingPassages;
use Ai\Domain\Entities\TranscriptionEntity;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

final class MeetingPassagesTest extends TestCase
{
    public function testAPassageIsKeptBesideTheRecordingsMarkersAndTakenBack(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $meeting = $this->createMock(TranscriptionEntity::class);
        $stored = '[{"id":"old","t":3,"type":"decision"}]';
        $meeting->method('getMeta')->willReturnCallback(static function () use (&$stored) {
            return $stored;
        });
        $meeting->method('addMeta')->willReturnCallback(static function (string $key, mixed $value) use (&$stored, $meeting) {
            $stored = $value;

            return $meeting;
        });
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $passages = new MeetingPassages($manager);

        $markers = $passages->add($meeting, $user, 'comment', 12.5, 'À vérifier');

        self::assertCount(2, $markers);
        self::assertSame('comment', $markers[1]['type']);
        self::assertSame(12.5, $markers[1]['t']);
        self::assertSame((string) $user->getId(), $markers[1]['author_id']);

        self::assertCount(1, $passages->remove($meeting, $markers[1]['id']));
        self::assertSame('old', $passages->forMeeting($meeting)[0]['id']);
    }
}
