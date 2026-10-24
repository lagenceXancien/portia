<?php

declare(strict_types=1);

namespace Tests\Unit\Watch;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Services\AlertRecipients;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Email\EmailService;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Watch\Domain\Entities\WatchDigestEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Infrastructure\Notifications\DefaultWatchNotificationGateway;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Trou n°9: a watch's or a routine's alerts also go to the members and teams its creator chose. */
final class AlertRecipientsTest extends TestCase
{
    public function testOnlyWellFormedEntriesAreKept(): void
    {
        $id = '01a14546-8b5c-72a5-b130-88b2691c160f';
        $recipients = $this->recipients([], []);
        self::assertSame(["user:$id", "team:$id"], $recipients->entries(["user:$id", "team:$id", "user:$id"]));
        self::assertSame([], $recipients->entries(null));
        self::assertNull($recipients->entries(['someone@example.test']));
        self::assertNull($recipients->entries('user:' . $id));
    }

    public function testTheChosenWhoSeeTheFolderAreToldOnceButNeverTheCreatorNorThoseWhoLeft(): void
    {
        [$creator, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website', $creator);
        $team = new WorkFolderEntity($workspace, WorkFolderType::TEAM, 'North', $creator);
        $ana = $this->member($workspace, 'ana@example.test');
        $bob = $this->member($workspace, 'bob@example.test');
        $cleo = $this->member($workspace, 'cleo@example.test');
        $dan = $this->member($workspace, 'dan@example.test');
        $outsider = new UserEntity(new Email('out@example.test'), new FirstName('Out'), new LastName('Sider'));

        // Bob and Cleo are in the team; Dan cannot see the folder; Cleo asked to stop.
        $reads = [
            (string) $team->getId() => [(string) $bob->getId(), (string) $cleo->getId()],
            (string) $folder->getId() => [(string) $creator->getId(), (string) $ana->getId(), (string) $bob->getId(), (string) $cleo->getId(), (string) $outsider->getId()],
        ];
        $recipients = $this->recipients($reads, [$team]);

        $people = $recipients->people($folder, [
            'user:' . $creator->getId(), 'user:' . $ana->getId(), 'user:' . $dan->getId(),
            'user:' . $outsider->getId(), 'team:' . $team->getId(), 'user:' . $bob->getId(),
        ], [(string) $cleo->getId()], $creator);

        self::assertSame(['ana@example.test', 'bob@example.test'], array_map(static fn (UserEntity $p): string => $p->getEmail()->value, $people));
        self::assertSame([], $recipients->people(null, ['user:' . $ana->getId()], [], $creator), 'no folder, no one else');
    }

    public function testTheCreatorGetsTheWatchEmailAsBeforeAndOthersGetItWithAWayOut(): void
    {
        [$creator, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $creator);
        $ana = $this->member($workspace, 'ana@example.test');
        $watch = new WatchEntity($workspace, $folder, $creator, 'Marche', WatchMode::URL, new WatchConfiguration(timezone: 'UTC'));
        $watch->setAlertRecipients(['user:' . $ana->getId()]);
        $end = new DateTimeImmutable('2026-07-22T08:00:00Z');
        $digest = (new WatchDigestEntity($watch, $end->modify('-1 day'), $end, $end, 'UTC'))->render('Synthese', ['signal-1']);

        $email = $this->createMock(EmailService::class);
        $email->expects(self::once())->method('sendTemplateOrFail')
            ->with('preset-tests@example.test', '@emails/watch-digest.twig', self::callback(static fn (array $c): bool => !isset($c['stop_url'])));
        $email->expects(self::once())->method('sendTemplate')
            ->with('ana@example.test', '@emails/watch-digest.twig', self::callback(
                static fn (array $c): bool => str_starts_with($c['stop_url'], 'https://app.example.test/app/alerts/stop?watch=')
            ));
        $reads = [(string) $folder->getId() => [(string) $creator->getId(), (string) $ana->getId()]];
        $gateway = new DefaultWatchNotificationGateway($email, new CanonicalPublicUrl('app.example.test', true), recipients: $this->recipients($reads, []));

        $gateway->deliverDigest($digest, 'email', 'digest-key');

        // Once out, Ana is no longer written to.
        $watch->muteRecipient((string) $ana->getId());
        self::assertSame([(string) $ana->getId()], $watch->getMutedRecipients());
        self::assertSame(['user:' . $ana->getId()], $watch->getAlertRecipients());
    }

    private function member(\Workspace\Domain\Entities\WorkspaceEntity $workspace, string $email): UserEntity
    {
        $member = new UserEntity(new Email($email), new FirstName(ucfirst(strtok($email, '@'))), new LastName('Member'));
        $workspace->addUser($member);

        return $member;
    }

    /**
     * @param array<string,list<string>> $reads folder id => ids of the people who can read it
     * @param list<WorkFolderEntity> $teams
     */
    private function recipients(array $reads, array $teams): AlertRecipients
    {
        $access = $this->createMock(WorkFolderAccessControl::class);
        $access->method('isGranted')->willReturnCallback(
            static fn (Permission $permission, UserEntity $user, $folder): bool => in_array((string) $user->getId(), $reads[(string) $folder->getId()] ?? [], true)
        );
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturnCallback(static function (Id $id) use ($teams): WorkFolderEntity {
            foreach ($teams as $team) {
                if ($team->getId()->equals($id)) {
                    return $team;
                }
            }
            throw new \RuntimeException('not found');
        });

        return new AlertRecipients($folders, $access);
    }
}
