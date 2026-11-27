<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Authorization\AdminForbiddenPage;
use Presentation\Authorization\AdminRoutePermissions;
use Presentation\Exceptions\ForbiddenException;
use Presentation\Middlewares\AuthorizationMiddleware;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Admin roles, lot 2: a page the role does not open answers 403 with the
 * page of the admin, rendered by the view middleware; the API keeps its
 * JSON 403, and the page that was asked for never runs.
 */
final class AdminForbiddenPageTest extends TestCase
{
    private bool $pageRan = false;

    public function testARefusedPageShowsTheForbiddenPageInTheAdminLayout(): void
    {
        $rendered = null;
        $view = $this->createMock(ViewMiddleware::class);
        $view->expects(self::once())->method('process')->willReturnCallback(
            function (ServerRequestInterface $request, RequestHandlerInterface $handler) use (&$rendered): ResponseInterface {
                $rendered = $handler->handle($request);

                return $rendered;
            },
        );

        $response = $this->middleware($view)->process($this->request('/admin/coupons', 'GET'), $this->page());

        self::assertSame(403, $response->getStatusCode());
        self::assertInstanceOf(ViewResponse::class, $rendered);
        self::assertSame(AdminForbiddenPage::TEMPLATE, $rendered->getTemplate());
        self::assertSame(['missing_permission' => AdminPermission::COUPONS_VIEW->value], $rendered->getData());
        self::assertFalse($this->pageRan, 'the refused page never runs');
    }

    public function testARefusedApiCallStillAnswersInJson(): void
    {
        $view = $this->createMock(ViewMiddleware::class);
        $view->expects(self::never())->method('process');

        $this->expectException(ForbiddenException::class);
        $this->middleware($view)->process($this->request('/admin/api/coupons', 'GET'), $this->page());
    }

    public function testAnAllowedPageRunsAsBefore(): void
    {
        $view = $this->createMock(ViewMiddleware::class);
        $view->expects(self::never())->method('process');

        $response = $this->middleware($view)->process($this->request('/admin/users', 'GET'), $this->page());

        self::assertSame(204, $response->getStatusCode());
        self::assertTrue($this->pageRan);
    }

    private function middleware(ViewMiddleware $view): AuthorizationMiddleware
    {
        return new AuthorizationMiddleware(new AdminRoutePermissions(), new AdminForbiddenPage($view));
    }

    private function request(string $path, string $method): ServerRequestInterface
    {
        $user = new UserEntity(new Email('reader@example.test'), new FirstName('Rea'), new LastName('Der'));
        $user->setAdminRole(new AdminRoleEntity('Comptes', null, [AdminPermission::USERS_VIEW]));

        return (new ServerRequest([], [], $path, $method))->withAttribute(UserEntity::class, $user);
    }

    private function page(): RequestHandlerInterface
    {
        return new class (function (): void {
            $this->pageRan = true;
        }) implements RequestHandlerInterface {
            public function __construct(private \Closure $ran)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->ran)();

                return new EmptyResponse();
            }
        };
    }
}
