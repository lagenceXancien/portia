<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentAudience;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use Workspace\Domain\Entities\WorkspaceEntity;

/** Trou n°3 : l'Agent que le propriétaire n'a pas réglé reste caché ; il l'ouvre par poste ou par personne. */
final class AgentAudienceTest extends TestCase
{
    private const AGENT = 'agent-media';
    private const POSITION = '0b7e2a4c-6c1f-4d7e-9a51-2f3c8d9e1a10';

    private AgentAudience $audience;
    private UserEntity $owner;
    private UserEntity $member;
    private WorkspaceEntity $workspace;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->audience = new AgentAudience(new MissionStore($db));
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $this->workspace = $this->owner->getCurrentWorkspace();
        $this->member = new UserEntity(new Email('media@example.test'), new FirstName('Bob'), new LastName('Media'));
        $this->workspace->addUser($this->member);
    }

    public function testAnAgentTheOwnerHasNotSetIsHiddenFromMembersButNotFromTheOwner(): void
    {
        self::assertFalse($this->audience->allows($this->workspace, $this->member, self::AGENT));
        self::assertTrue($this->audience->allows($this->workspace, $this->owner, self::AGENT));
    }

    public function testTheOwnerOpensAnAgentToAPositionAndTheAgentKnowsIt(): void
    {
        $this->save(['positions' => [self::POSITION]]);

        self::assertTrue($this->audience->allows($this->workspace, $this->member, self::AGENT));
        self::assertSame(['name' => 'Media buyer', 'description' => 'Achète les espaces.'],
            $this->audience->positionOf($this->workspace, $this->member));
    }

    public function testTheOwnerCanOpenAnAgentToOnePersonOnly(): void
    {
        $this->save(['users' => [(string) $this->member->getId()]], members: []);

        self::assertTrue($this->audience->allows($this->workspace, $this->member, self::AGENT));
        self::assertNull($this->audience->positionOf($this->workspace, $this->member));
    }

    public function testAnAgentOpenedToAllMembersReachesEvenSomeoneWithoutAPosition(): void
    {
        $this->save(['all' => true], members: []);

        self::assertTrue($this->audience->allows($this->workspace, $this->member, self::AGENT));
    }

    public function testAnAgentOpenedToAnotherPositionStaysHidden(): void
    {
        $this->save(['positions' => []]);

        self::assertFalse($this->audience->allows($this->workspace, $this->member, self::AGENT));
    }

    public function testOnlyTheOwnerSetsPositions(): void
    {
        $this->expectExceptionObject(new MissionException('workspace_owner_required', 403));
        $this->audience->save($this->workspace, $this->member, ['positions' => []], [self::AGENT]);
    }

    public function testAnAgentNotOpenedToTheWorkspaceIsRefused(): void
    {
        $this->expectExceptionObject(new MissionException('agent_not_available', 404));
        $this->audience->save($this->workspace, $this->owner, ['agents' => ['other' => ['positions' => []]]], [self::AGENT]);
    }

    /** @param array<string,mixed> $audience */
    private function save(array $audience, ?array $members = null): void
    {
        $this->audience->save($this->workspace, $this->owner, [
            'positions' => [['id' => self::POSITION, 'name' => ' Media buyer ', 'description' => 'Achète les espaces.']],
            'members' => $members ?? [(string) $this->member->getId() => self::POSITION],
            'agents' => [self::AGENT => $audience],
        ], [self::AGENT]);
    }
}
