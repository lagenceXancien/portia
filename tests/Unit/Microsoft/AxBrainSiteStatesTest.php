<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Application\Governance\AxBrainSiteStates;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

/**
 * AX Brain and SharePoint, lot 1: a site's state in one word, read from its
 * Selected grants: waiting for Microsoft's consent, read only, ready, error.
 */
final class AxBrainSiteStatesTest extends TestCase
{
    private const SITE = 'agencex.sharepoint.com,site-id,web-id';

    private MicrosoftTenantConnectionEntity $connection;

    private SharePointSiteConnectionEntity $site;

    protected function setUp(): void
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $owner->createWorkspace(new Name('Agence X'));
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
            self::SITE,
            'https://agencex.sharepoint.com/sites/Process',
            new SharePointUrlPolicy(),
        );
    }

    public function testASiteWithoutConsentWaitsForMicrosoftAndNamesTheMissingApps(): void
    {
        $delegated = $this->grant(GraphAccessMode::DELEGATED, SelectedGrantRole::READ);

        $described = (new AxBrainSiteStates())->describe($this->site, [$delegated], [], true);

        self::assertSame(AxBrainSiteStates::WAITING_CONSENT, $described['state']);
        self::assertSame(['delegated', 'service'], $described['missing'], 'declared but not verified counts as missing');
        self::assertSame('Process', $described['label']);
        self::assertSame([], $described['libraries']);
    }

    public function testBothReadsVerifiedMakeTheSiteReadOnly(): void
    {
        $delegated = $this->grant(GraphAccessMode::DELEGATED, SelectedGrantRole::READ);
        $delegated->recordProbe(SelectedGrantRole::READ);
        $service = $this->grant(GraphAccessMode::SERVICE, SelectedGrantRole::READ);
        $service->recordProbe(SelectedGrantRole::READ);
        $this->site->verify(SelectedGrantRole::READ, SelectedGrantRole::READ);
        $library = new SharePointDriveSelectionEntity($this->site, 'drive-1', '7. PROCESS', 'https://agencex.sharepoint.com/sites/Process/Shared', new SharePointUrlPolicy());

        $described = (new AxBrainSiteStates())->describe($this->site, [$delegated, $service], [$library], true);

        self::assertSame(AxBrainSiteStates::READ_ONLY, $described['state']);
        self::assertSame([], $described['missing']);
        self::assertSame('7. PROCESS', $described['libraries'][0]['name']);
        self::assertFalse($described['write']['declared']);
    }

    public function testAVerifiedWriteGrantMakesTheSiteReady(): void
    {
        $delegated = $this->grant(GraphAccessMode::DELEGATED, SelectedGrantRole::READ);
        $delegated->requireDelegatedWrite();
        $service = $this->grant(GraphAccessMode::SERVICE, SelectedGrantRole::READ);
        $service->recordProbe(SelectedGrantRole::READ);

        $asked = (new AxBrainSiteStates())->describe($this->site, [$delegated, $service], [], true);
        $delegated->recordProbe(SelectedGrantRole::WRITE);
        $ready = (new AxBrainSiteStates())->describe($this->site, [$delegated, $service], [], true);

        self::assertSame(AxBrainSiteStates::WAITING_CONSENT, $asked['state'], 'write asked, Microsoft has not confirmed it');
        self::assertTrue($asked['write']['declared']);
        self::assertSame(AxBrainSiteStates::READY, $ready['state']);
        self::assertTrue($ready['write']['verified']);
    }

    public function testALostConnectionOrAStaleSiteIsAnError(): void
    {
        $states = new AxBrainSiteStates();
        $delegated = $this->grant(GraphAccessMode::DELEGATED, SelectedGrantRole::READ);

        $lost = $states->describe($this->site, [$delegated], [], false);
        $this->site->markStale('selected_role_insufficient');
        $stale = $states->describe($this->site, [$delegated], [], true);

        self::assertSame([AxBrainSiteStates::ERROR, 'connection_inactive'], [$lost['state'], $lost['reason']]);
        self::assertSame([AxBrainSiteStates::ERROR, 'selected_role_insufficient'], [$stale['state'], $stale['reason']]);
    }

    public function testGrantsOfAnotherSiteAreIgnored(): void
    {
        $other = new MicrosoftSelectedGrantEntity(
            $this->connection->getWorkspace(),
            $this->connection,
            $this->connection->getDelegatedClientId(),
            'agencex.sharepoint.com,other-site,web-id',
            GraphAccessMode::DELEGATED,
            SelectedGrantRole::READ,
        );
        $other->recordProbe(SelectedGrantRole::READ);

        $described = (new AxBrainSiteStates())->describe($this->site, [$other], [], true);

        self::assertSame(AxBrainSiteStates::WAITING_CONSENT, $described['state']);
        self::assertSame([], $described['grants']);
    }

    private function grant(GraphAccessMode $mode, SelectedGrantRole $role): MicrosoftSelectedGrantEntity
    {
        $client = $mode === GraphAccessMode::DELEGATED
            ? $this->connection->getDelegatedClientId()
            : $this->connection->getServiceClientId();

        return new MicrosoftSelectedGrantEntity($this->connection->getWorkspace(), $this->connection, $client, self::SITE, $mode, $role);
    }
}
