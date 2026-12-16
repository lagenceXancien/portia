<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Application\SharePoint\SharePointDrive;
use Microsoft\Application\SharePoint\SharePointLibraryInUseException;
use Microsoft\Application\SharePoint\SharePointSiteResolverInterface;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Application\Write\SharePointWriteAdapterInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

/**
 * AX Brain and SharePoint, lot 2: a site follows several libraries.
 * Following one twice changes nothing; a library some folder is bound to
 * cannot be left.
 */
final class SharePointLibrariesTest extends TestCase
{
    private UserEntity $owner;

    private MicrosoftTenantConnectionEntity $connection;

    private SharePointSiteConnectionEntity $site;

    private SharePointDriveSelectionEntity $followed;

    private SharePointDriveSelectionRepositoryInterface&MockObject $drives;

    private SharePointBindingRepositoryInterface&MockObject $bindings;

    private EntityManagerInterface&MockObject $entityManager;

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $this->owner->createWorkspace(new Name('Agence X'));
        $this->connection = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $this->connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $this->connection->activate();
        $this->site = new SharePointSiteConnectionEntity(
            $workspace,
            $this->connection,
            'agencex.sharepoint.com,site-id,web-id',
            'https://agencex.sharepoint.com/sites/Process',
            new SharePointUrlPolicy(),
        );
        $this->site->verify(SelectedGrantRole::READ, SelectedGrantRole::READ);
        $this->followed = new SharePointDriveSelectionEntity(
            $this->site,
            'b!drive-process',
            '7. PROCESS',
            'https://agencex.sharepoint.com/sites/Process/Shared%20Documents',
            new SharePointUrlPolicy(),
            'root-item',
        );
        $this->drives = $this->createMock(SharePointDriveSelectionRepositoryInterface::class);
        $this->bindings = $this->createMock(SharePointBindingRepositoryInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
    }

    public function testFollowingALibraryAlreadyFollowedReturnsItWithoutASecondRow(): void
    {
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('drives')->willReturn([new SharePointDrive('b!drive-process', '7. PROCESS', 'https://agencex.sharepoint.com/sites/Process/Shared%20Documents')]);
        $browser->expects(self::never())->method('root');
        $this->drives->method('findForWorkspaceSiteAndDrive')->willReturn($this->followed);
        $this->drives->expects(self::never())->method('add');

        $again = $this->service($browser)->selectDrive($this->owner, $this->context(), $this->site, 'b!drive-process');

        self::assertSame($this->followed, $again);
    }

    public function testALibraryBoundToAFolderCannotBeLeft(): void
    {
        $binding = $this->createMock(SharePointBindingEntity::class);
        $binding->method('getDrive')->willReturn($this->followed);
        $this->bindings->method('listForWorkspaceSite')->willReturn([$binding]);
        $this->drives->expects(self::never())->method('remove');

        $this->expectException(SharePointLibraryInUseException::class);
        $this->service($this->createMock(SharePointBrowserInterface::class))->unselectDrive($this->owner, $this->followed);
    }

    public function testAFreeLibraryIsLeftAndTheChangeIsWritten(): void
    {
        $this->bindings->method('listForWorkspaceSite')->willReturn([]);
        $this->drives->expects(self::once())->method('remove')->with($this->followed);
        $this->entityManager->expects(self::once())->method('flush');

        $this->service($this->createMock(SharePointBrowserInterface::class))->unselectDrive($this->owner, $this->followed);
    }

    private function service(SharePointBrowserInterface $browser): SharePointConnectionService
    {
        return new SharePointConnectionService(
            $this->createMock(SharePointSiteResolverInterface::class),
            $browser,
            $this->createMock(MicrosoftSelectedGrantRepositoryInterface::class),
            $this->createMock(SharePointSiteConnectionRepositoryInterface::class),
            $this->drives,
            $this->bindings,
            new SharePointUrlPolicy(),
            $this->createMock(SharePointImportJobRepositoryInterface::class),
            $this->createMock(SharePointWriteOperationRepositoryInterface::class),
            $this->createMock(SharePointWriteAdapterInterface::class),
            $this->entityManager,
        );
    }

    private function context(): GraphSecurityContext
    {
        return new GraphSecurityContext(
            $this->site->getWorkspace()->getId(),
            $this->connection->getId(),
            $this->connection->getTenantId(),
            $this->connection->getDelegatedClientId(),
            GraphAccessMode::DELEGATED,
            'drive_select',
            new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );
    }
}
