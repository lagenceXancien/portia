<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\SharePoint\SharePointBindingFollower;
use Microsoft\Application\SharePoint\SharePointBindingRelocation;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * AX Brain et SharePoint, lot 7 : un dossier renommé dans SharePoint l'est
 * dans Portia, un dossier déplacé sous un autre dossier relié suit, un
 * dossier disparu est marqué et rien d'autre ne bouge, un dossier inchangé
 * ne change rien.
 */
final class SharePointBindingFollowerTest extends TestCase
{
    private UserEntity $owner;

    private WorkspaceEntity $workspace;

    private SharePointDriveSelectionEntity $drive;

    private WorkFolderEntity $team;

    private WorkFolderEntity $client;

    private SharePointBindingEntity $teamBinding;

    private SharePointBindingEntity $clientBinding;

    private SharePointBrowserInterface&MockObject $browser;

    private SharePointBindingRepositoryInterface&MockObject $bindings;

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $this->workspace = $this->owner->createWorkspace(new Name('Agence X'));
        $connection = new MicrosoftTenantConnectionEntity($this->workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $connection->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity($this->workspace, $connection, 'agencex.sharepoint.com,site,web', 'https://agencex.sharepoint.com/sites/Process', $urls);
        $site->verify(SelectedGrantRole::READ, SelectedGrantRole::READ);
        $this->drive = new SharePointDriveSelectionEntity($site, 'b!drive', '7. PROCESS', 'https://agencex.sharepoint.com/sites/Process/Shared%20Documents', $urls, 'root-item');
        $this->team = new WorkFolderEntity($this->workspace, WorkFolderType::TEAM, 'Pôle Créa', $this->owner);
        $this->client = (new WorkFolderEntity($this->workspace, WorkFolderType::CLIENT, 'Orange', $this->owner))->setParent($this->team);
        $this->teamBinding = new SharePointBindingEntity($this->team, $site, $this->drive, 'item-crea', '/Pôle Créa', includeSubfolders: false);
        $this->clientBinding = new SharePointBindingEntity($this->client, $site, $this->drive, 'item-orange', '/Pôle Créa/Orange', includeSubfolders: false);
        $this->browser = $this->createMock(SharePointBrowserInterface::class);
        $this->bindings = $this->createMock(SharePointBindingRepositoryInterface::class);
        $this->bindings->method('findForWorkspaceWorkFolder')->willReturnCallback(
            fn ($workspaceId, WorkFolderEntity $folder): ?SharePointBindingEntity => $folder === $this->team ? $this->teamBinding : null,
        );
    }

    public function testAFolderRenamedInSharePointIsRenamedHere(): void
    {
        $this->browser->method('item')->willReturn($this->item('item-orange', 'Orange CI', 'item-crea'));

        $outcome = $this->follower()->follow($this->clientBinding);

        self::assertSame(SharePointBindingFollower::RENAMED, $outcome);
        self::assertSame('Orange CI', $this->client->getName());
        self::assertSame('/Pôle Créa/Orange CI', $this->clientBinding->getDisplayPath());
        self::assertNotNull($this->clientBinding->getLastFollowedAt());
    }

    public function testAFolderMovedUnderAnotherBoundFolderMovesHere(): void
    {
        $digital = new WorkFolderEntity($this->workspace, WorkFolderType::TEAM, 'Pôle Digital', $this->owner);
        $digitalBinding = new SharePointBindingEntity($digital, $this->drive->getSite(), $this->drive, 'item-digital', '/Pôle Digital', includeSubfolders: false);
        $this->bindings->method('findActiveForDriveItem')->willReturnCallback(
            static fn ($drive, string $itemId): ?SharePointBindingEntity => $itemId === 'item-digital' ? $digitalBinding : null,
        );
        $this->browser->method('item')->willReturn($this->item('item-orange', 'Orange', 'item-digital'));

        $outcome = $this->follower()->follow($this->clientBinding);

        self::assertSame(SharePointBindingFollower::MOVED, $outcome);
        self::assertSame($digital, $this->client->getParent());
        self::assertSame('/Pôle Digital/Orange', $this->clientBinding->getDisplayPath());
    }

    public function testAFolderMovedWhereNothingIsBoundOnlyChangesItsPath(): void
    {
        $this->bindings->method('findActiveForDriveItem')->willReturn(null);
        $this->browser->method('item')->willReturn($this->item('item-orange', 'Orange', 'item-archives'));
        $this->browser->method('breadcrumbs')->willReturn([
            $this->item('root-item', 'Documents', null),
            $this->item('item-archives', 'Archives', 'root-item'),
        ]);

        $outcome = $this->follower()->follow($this->clientBinding);

        self::assertSame(SharePointBindingFollower::RELOCATED, $outcome);
        self::assertSame($this->team, $this->client->getParent(), 'the folder stays where it is');
        self::assertSame('/Archives/Orange', $this->clientBinding->getDisplayPath());
    }

    public function testAFolderGoneFromSharePointIsMarkedAndNothingElseMoves(): void
    {
        $this->browser->method('item')->willThrowException(new GraphClientException('GRAPH_NOT_FOUND', 'gone', 404));

        $outcome = $this->follower()->follow($this->clientBinding);

        self::assertSame(SharePointBindingFollower::MISSING, $outcome);
        self::assertSame(SharePointResourceState::DELETED, $this->clientBinding->getState());
        self::assertSame('Orange', $this->client->getName());
        self::assertSame($this->team, $this->client->getParent());
    }

    public function testAnUnchangedFolderChangesNothing(): void
    {
        $this->browser->method('item')->willReturn($this->item('item-orange', 'Orange', 'item-crea'));
        $this->browser->expects(self::never())->method('breadcrumbs');

        $outcome = $this->follower()->follow($this->clientBinding);

        self::assertSame(SharePointBindingFollower::UNCHANGED, $outcome);
        self::assertSame('/Pôle Créa/Orange', $this->clientBinding->getDisplayPath());
    }

    public function testASharePointHiccupSkipsTheBindingUntilNextTime(): void
    {
        $this->browser->method('item')->willThrowException(new GraphClientException('GRAPH_THROTTLED', 'later', 429));

        $outcome = $this->follower()->follow($this->clientBinding);

        self::assertSame(SharePointBindingFollower::SKIPPED, $outcome);
        self::assertSame(SharePointResourceState::ACTIVE, $this->clientBinding->getState());
        self::assertNotNull($this->clientBinding->getLastFollowedAt(), 'the batch moves on');
    }

    private function follower(): SharePointBindingFollower
    {
        $em = $this->createMock(EntityManagerInterface::class);

        return new SharePointBindingFollower(
            $this->bindings,
            $this->browser,
            $em,
            new SharePointBindingRelocation($this->bindings, $this->browser),
        );
    }

    private function item(string $id, string $name, ?string $parent): SharePointItem
    {
        return new SharePointItem($id, $name, true, 0, null, null, null, 'https://agencex.sharepoint.com/' . $id, $parent);
    }
}
