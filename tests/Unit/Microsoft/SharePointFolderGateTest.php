<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Application\Governance\SharePointFolderGate;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * AX Brain et SharePoint, lot 4 : SharePoint décide. Sans compte Microsoft
 * relié, le dossier relié est caché ; un refus de SharePoint le cache ; une
 * réponse favorable est gardée et ne rappelle pas Microsoft ; un dossier
 * non relié garde le partage Portia ; les dossiers cachés d'un espace sont
 * listés pour les requêtes SQL.
 */
final class SharePointFolderGateTest extends TestCase
{
    private UserEntity $owner;

    private UserEntity $member;

    private WorkspaceEntity $workspace;

    private MicrosoftTenantConnectionEntity $connection;

    private WorkFolderEntity $client;

    private WorkFolderEntity $project;

    private SharePointBindingEntity $binding;

    private SharePointBindingRepositoryInterface&MockObject $bindings;

    private MicrosoftWorkspaceIdentityRepositoryInterface&MockObject $identities;

    private DelegatedCredentialRepositoryInterface&MockObject $credentials;

    private SharePointBrowserInterface&MockObject $browser;

    /** @var array<string, string> */
    private array $cache = [];

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $this->member = new UserEntity(new Email('member@example.test'), new FirstName('Member'), new LastName('User'));
        $this->workspace = $this->owner->createWorkspace(new Name('Agence X'));
        $this->connection = new MicrosoftTenantConnectionEntity($this->workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $this->connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'),
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $this->connection->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity($this->workspace, $this->connection, 'agencex.sharepoint.com,site,web', 'https://agencex.sharepoint.com/sites/Process', $urls);
        $site->verify(SelectedGrantRole::READ, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity($site, 'b!drive', '7. PROCESS', 'https://agencex.sharepoint.com/sites/Process/Shared%20Documents', $urls, 'root-item');
        $this->client = new WorkFolderEntity($this->workspace, WorkFolderType::CLIENT, 'Orange', $this->owner);
        $this->project = (new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Tabaski 2026', $this->owner))->setParent($this->client);
        $this->binding = new SharePointBindingEntity($this->client, $site, $drive, 'item-orange', '/Clients/Orange', includeSubfolders: false);
        $this->bindings = $this->createMock(SharePointBindingRepositoryInterface::class);
        $this->bindings->method('findForWorkspaceWorkFolder')->willReturnCallback(
            fn ($workspaceId, WorkFolderEntity $folder): ?SharePointBindingEntity => $folder === $this->client ? $this->binding : null,
        );
        $this->bindings->method('listActiveForWorkspace')->willReturn([$this->binding]);
        $this->identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $this->credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $this->browser = $this->createMock(SharePointBrowserInterface::class);
        $this->cache = [];
    }

    public function testAMemberWithoutAMicrosoftAccountSeesNoBoundFolderNorWhatIsBelow(): void
    {
        $this->identities->method('findForWorkspaceConnectionAndUser')->willReturn(null);
        $this->browser->expects(self::never())->method('itemWithinRoot');

        $gate = $this->gate();

        self::assertFalse($gate->allows($this->member, $this->client));
        self::assertFalse($gate->allows($this->member, $this->project), 'the project below follows its client');
        self::assertSame([(string) $this->client->getId()], array_map('strval', $gate->hiddenFolderIds($this->member, $this->workspace)));
    }

    public function testSharePointsYesIsKeptAndMicrosoftIsNotAskedTwice(): void
    {
        $this->linkMember();
        $this->browser->expects(self::once())->method('itemWithinRoot')
            ->willReturn(new SharePointItem('item-orange', 'Orange', true, 0, null, null, null, 'https://agencex.sharepoint.com/o', null));

        $gate = $this->gate();
        self::assertTrue($gate->allows($this->member, $this->project));
        self::assertTrue($gate->allows($this->member, $this->client));
        self::assertSame([], $gate->hiddenFolderIds($this->member, $this->workspace));

        // A new request, same cache: still no call to Microsoft.
        self::assertTrue($this->gate()->allows($this->member, $this->client));
    }

    public function testSharePointsNoHidesTheFolder(): void
    {
        $this->linkMember();
        $this->browser->method('itemWithinRoot')->willThrowException(new GraphClientException('GRAPH_FORBIDDEN', 'no', 403));

        $gate = $this->gate();

        self::assertFalse($gate->allows($this->member, $this->client));
        self::assertSame('deny', $gate->decision($this->member, $this->binding));
    }

    public function testAnUncertainAnswerHidesTheFolderButIsNotKeptLong(): void
    {
        $this->linkMember();
        $this->browser->method('itemWithinRoot')->willThrowException(new GraphClientException('GRAPH_THROTTLED', 'later', 429));

        self::assertSame('unknown', $this->gate()->decision($this->member, $this->binding));
        self::assertSame(30, $this->ttls['sp'] ?? 30);
    }

    public function testBeyondTheBudgetTheAnswerIsUnknownWithoutAskingMicrosoft(): void
    {
        $this->linkMember();
        $this->browser->expects(self::never())->method('itemWithinRoot');

        self::assertSame('unknown', $this->gate()->decision($this->member, $this->binding, 0));
    }

    public function testAnUnboundFolderKeepsTheWorkspaceSharing(): void
    {
        $this->identities->expects(self::never())->method('findForWorkspaceConnectionAndUser');
        $loose = new WorkFolderEntity($this->workspace, WorkFolderType::CLIENT, 'Ecobank', $this->owner);

        self::assertTrue($this->gate()->allows($this->member, $loose));
    }

    /** @var array<string, int> */
    private array $ttls = [];

    private function gate(): SharePointFolderGate
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn (string $key) => $this->cache[$key] ?? null);
        $cache->method('set')->willReturnCallback(function (string $key, $value, $ttl = null): bool {
            $this->cache[$key] = $value;
            $this->ttls['sp'] = (int) $ttl;

            return true;
        });

        return new SharePointFolderGate($this->bindings, $this->identities, $this->credentials, $this->browser, $cache);
    }

    private function linkMember(): void
    {
        $identity = new MicrosoftWorkspaceIdentityEntity($this->workspace, $this->connection, $this->member, new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'));
        $this->identities->method('findForWorkspaceConnectionAndUser')->willReturn($identity);
        $credential = new DelegatedCredentialEntity($this->workspace, $this->connection, $identity, $this->connection->getDelegatedClientId());
        self::assertTrue($credential->isUsable(), 'a fresh credential on an active connection is usable');
        $this->credentials->method('findForWorkspaceIdentityAndApplication')->willReturn($credential);
    }
}
