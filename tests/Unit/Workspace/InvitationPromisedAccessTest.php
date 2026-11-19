<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email as UserEmail, FirstName, LastName};
use Workspace\Application\CommandHandlers\AcceptInvitationCommandHandler;
use Workspace\Application\Commands\AcceptInvitationCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\Events\InvitationAcceptedEvent;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\Email;
use Workspace\Domain\ValueObjects\Name;

/**
 * « Partager » for someone outside the workspace (« Projets », 18/11): the invitation keeps the access it promises,
 * one promise per project, and joining announces it so the access is granted.
 */
final class InvitationPromisedAccessTest extends TestCase
{
    public function testAnInvitationKeepsOnePromisePerProjectAndCanTakeItBack(): void
    {
        $owner = new UserEntity(new UserEmail('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $invitation = new WorkspaceInvitationEntity(new WorkspaceEntity($owner, new Name('Agence')), new Email('awa@example.test'));

        $invitation->promiseAccess('work_folder', 'p1', 'viewer', 'u1');
        $invitation->promiseAccess('work_folder', 'p1', 'editor', 'u1');
        $invitation->promiseAccess('work_folder', 'p2', 'viewer', 'u1');
        self::assertSame([
            ['type' => 'work_folder', 'id' => 'p1', 'role' => 'editor', 'by' => 'u1'],
            ['type' => 'work_folder', 'id' => 'p2', 'role' => 'viewer', 'by' => 'u1'],
        ], $invitation->getAccess());

        $invitation->withdrawAccess('work_folder', 'p1');
        $invitation->withdrawAccess('work_folder', 'p2');
        self::assertSame([], $invitation->getAccess());
    }

    public function testJoiningAnnouncesWhatTheInvitationPromised(): void
    {
        $owner = new UserEntity(new UserEmail('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $workspace = new WorkspaceEntity($owner, new Name('Agence'));
        $invitation = $this->invitationOf($workspace, 'awa@example.test');
        $invitation->promiseAccess('work_folder', 'p1', 'editor', (string) $owner->getId());

        $repo = $this->createMock(WorkspaceRepositoryInterface::class);
        $repo->method('ofId')->willReturn($workspace);
        $events = [];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event) use (&$events): object {
            $events[] = $event;

            return $event;
        });
        $awa = new UserEntity(new UserEmail('awa@example.test'), new FirstName('Awa'), new LastName('Mensah'));
        (new \ReflectionProperty(UserEntity::class, 'isEmailVerified'))->setValue($awa, new \User\Domain\ValueObjects\IsEmailVerified(true));

        (new AcceptInvitationCommandHandler($repo, $dispatcher))->handle(
            new AcceptInvitationCommand($awa, (string) $workspace->getId(), (string) $invitation->getId()->getValue()),
        );

        self::assertCount(1, $events);
        self::assertInstanceOf(InvitationAcceptedEvent::class, $events[0]);
        self::assertSame('p1', $events[0]->access[0]['id']);
        self::assertSame($awa, $events[0]->user);
    }

    private function invitationOf(WorkspaceEntity $workspace, string $email): WorkspaceInvitationEntity
    {
        $invitation = new WorkspaceInvitationEntity($workspace, new Email($email));
        (new \ReflectionProperty(WorkspaceEntity::class, 'invitations'))->getValue($workspace)->add($invitation);

        return $invitation;
    }
}
