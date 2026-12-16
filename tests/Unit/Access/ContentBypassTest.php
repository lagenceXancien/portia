<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ConsumptionResource;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Admin roles, lot 4, criterion of the lot: an admin opens another user's
 * content only with admin.content.bypass. A Support account without it is
 * refused another user's library, a super administrator still opens it.
 */
final class ContentBypassTest extends TestCase
{
    private DocumentEntity $document;

    private AccessDecisionService $access;

    protected function setUp(): void
    {
        $owner = $this->account('owner@example.test');
        $this->document = new DocumentEntity($owner->getCurrentWorkspace(), $owner, new Model('test'), new Title('Private'));
        $this->access = new AccessDecisionService(
            $this->createMock(ResourceAccessGrantRepositoryInterface::class),
            new AccessResourceDescriptorFactory(),
        );
    }

    public function testASupportAccountWithoutTheBypassIsRefusedAnotherUsersLibrary(): void
    {
        $support = $this->account('support@example.test', new AdminRoleEntity('Support', null, [
            AdminPermission::USERS_MANAGE,
            AdminPermission::WORKSPACES_MANAGE,
            AdminPermission::FEEDBACK_MANAGE,
        ]));

        self::assertFalse($this->access->isGranted(AccessCapability::READ, $support, $this->document));
        self::assertFalse((new LibraryItemReadPolicy())->isGranted($support, $this->document));
        self::assertFalse(ConsumptionResource::seesMembers($this->document->getWorkspace(), $support));

        $this->expectException(NotFoundException::class);
        $this->control()->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $support, $this->document);
    }

    public function testASuperAdministratorStillOpensIt(): void
    {
        $super = $this->account('root@example.test', AdminRoleEntity::superAdministrator());

        self::assertTrue($this->access->isGranted(AccessCapability::READ, $super, $this->document));
        self::assertTrue((new LibraryItemReadPolicy())->isGranted($super, $this->document));
        self::assertTrue($this->control()->isGranted(Permission::LIBRARY_ITEM_READ, $super, $this->document));
        self::assertTrue(ConsumptionResource::seesMembers($this->document->getWorkspace(), $super));
    }

    public function testACustomRoleWithTheBypassOpensItToo(): void
    {
        $auditor = $this->account('auditor@example.test', new AdminRoleEntity('Audit', null, [AdminPermission::CONTENT_BYPASS]));

        self::assertTrue($this->access->isGranted(AccessCapability::READ, $auditor, $this->document));
        self::assertTrue($this->control()->isGranted(Permission::LIBRARY_ITEM_READ, $auditor, $this->document));
    }

    private function control(): LibraryItemAccessControl
    {
        return new LibraryItemAccessControl($this->createMock(Dispatcher::class), new LibraryItemReadPolicy(), $this->access);
    }

    private function account(string $email, ?AdminRoleEntity $role = null): UserEntity
    {
        $user = new UserEntity(new Email($email), new FirstName('Some'), new LastName('One'));
        $user->setAdminRole($role);

        return $user;
    }
}
