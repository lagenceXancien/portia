<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Migrations\MySql\Version46810 as Catalogue;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\ForbiddenException;
use Presentation\Exceptions\UnauthorizedException;
use Presentation\Middlewares\AuthorizationMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

require_once dirname(__DIR__, 3) . '/migrations/mysql/Version46810.php';

/**
 * Admin roles, lot 1, the third gate: the role must hold the right of the
 * URL. The templates come from the migration, so the test reads what the
 * recette will get.
 */
final class AdminRoleGateTest extends TestCase
{
    private const ID = '0199c0de-0000-7000-8000-000000000001';

    public function testTheSystemRoleReachesEverythingIncludingAnUnknownPage(): void
    {
        $super = $this->user(AdminRoleEntity::superAdministrator());

        self::assertSame(204, $this->process('/admin/api/update', 'POST', $super));
        self::assertSame(204, $this->process('/admin/settings/openai', 'GET', $super));
        self::assertSame(204, $this->process('/admin/page-added-tomorrow', 'GET', $super));
    }

    public function testAReadOnlyAccountReadsTheUsersAndCannotChangeThem(): void
    {
        $reader = $this->user($this->template('Lecture seule'));

        self::assertSame(204, $this->process('/admin/api/users', 'GET', $reader), '(b) of the spec: 200 on GET');
        self::assertSame(204, $this->process('/admin/users', 'GET', $reader));
        self::assertSame(204, $this->process('/admin', 'GET', $reader));

        $this->assertForbidden('/admin/api/users/' . self::ID, 'PATCH', $reader, AdminPermission::USERS_MANAGE);
    }

    public function testSupportManagesAccountsButNeitherDeletesNorSeesBilling(): void
    {
        $support = $this->user($this->template('Support'));

        self::assertSame(204, $this->process('/admin/api/users', 'POST', $support));
        self::assertSame(204, $this->process('/admin/api/users/export', 'POST', $support), 'an export reads');
        self::assertSame(204, $this->process('/admin/plans', 'GET', $support), 'plans are read');

        $this->assertForbidden('/admin/api/users/' . self::ID, 'DELETE', $support, AdminPermission::USERS_DELETE);
        $this->assertForbidden('/admin/coupons', 'GET', $support, AdminPermission::COUPONS_VIEW);
        $this->assertForbidden('/admin/api/plans', 'POST', $support, AdminPermission::PLANS_MANAGE);
    }

    public function testBillingSeesTheAccountsAndManagesTheMoney(): void
    {
        $billing = $this->user($this->template('Facturation'));

        self::assertSame(204, $this->process('/admin/users', 'GET', $billing));
        self::assertSame(204, $this->process('/admin/api/coupons', 'POST', $billing));
        self::assertSame(204, $this->process('/admin/api/orders/export', 'POST', $billing));

        $this->assertForbidden('/admin/api/users/' . self::ID, 'PATCH', $billing, AdminPermission::USERS_MANAGE);
        $this->assertForbidden('/admin/api/payouts/' . self::ID, 'PATCH', $billing, AdminPermission::PAYOUTS_APPROVE);
        $this->assertForbidden('/admin/agents', 'GET', $billing, AdminPermission::AGENTS_VIEW);
    }

    public function testSecretSettingsAreClosedToTheTemplates(): void
    {
        $catalogue = $this->user($this->template('Catalogue IA'));

        self::assertSame(204, $this->process('/admin/settings/general', 'GET', $catalogue));
        $this->assertForbidden('/admin/settings/openai', 'GET', $catalogue, AdminPermission::SETTINGS_SECRETS);
        $this->assertForbidden('/admin/api/options/smtp', 'POST', $catalogue, AdminPermission::SETTINGS_SECRETS);
        $this->assertForbidden('/admin/api/options', 'POST', $catalogue, AdminPermission::SETTINGS_MANAGE);
    }

    public function testAnUnknownUrlIsClosedToEveryRoleButTheSystemOne(): void
    {
        $reader = $this->user($this->template('Lecture seule'));

        try {
            $this->process('/admin/page-added-tomorrow', 'GET', $reader);
            self::fail('an unknown page opened');
        } catch (ForbiddenException $exception) {
            self::assertSame(403, $exception->statusCode->value);
            self::assertSame([], $exception->details, 'no right to name: the table does not know the page');
        }
    }

    public function testAMemberIsStillSentBackToTheApp(): void
    {
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Bea'), new LastName('Member'));

        self::assertSame(302, $this->process('/admin/users', 'GET', $member));
        $this->expectException(UnauthorizedException::class);
        $this->process('/admin/api/users', 'GET', $member);
    }

    private function assertForbidden(string $path, string $method, UserEntity $user, AdminPermission $missing): void
    {
        try {
            $this->process($path, $method, $user);
            self::fail($method . ' ' . $path . ' opened');
        } catch (ForbiddenException $exception) {
            self::assertSame(403, $exception->statusCode->value);
            self::assertSame(['permission' => $missing->value], $exception->details);
        }
    }

    private function process(string $path, string $method, UserEntity $user): int
    {
        $request = (new ServerRequest([], [], $path, $method))->withAttribute(UserEntity::class, $user);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new EmptyResponse();
            }
        };

        return (new AuthorizationMiddleware())->process($request, $handler)->getStatusCode();
    }

    private function template(string $name): AdminRoleEntity
    {
        return new AdminRoleEntity(
            $name,
            Catalogue::TEMPLATES[$name]['description'],
            array_map(AdminPermission::from(...), Catalogue::permissions($name)),
        );
    }

    private function user(AdminRoleEntity $role): UserEntity
    {
        $local = strtolower((string) preg_replace('/[^a-z]/i', '', $role->getName()));
        $user = new UserEntity(new Email($local . '@example.test'), new FirstName('Some'), new LastName('Admin'));
        $user->setAdminRole($role);

        return $user;
    }
}
