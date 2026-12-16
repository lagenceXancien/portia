<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use PHPUnit\Framework\TestCase;
use Presentation\Authorization\AdminRoutePermissions;
use Psr\Http\Server\RequestHandlerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use User\Domain\ValueObjects\AdminPermission;

/**
 * Admin roles, lot 1: every back-office route has a right in the table, so a
 * route the table forgets closes instead of opening; GET asks « view », the
 * writes « manage », the sensitive actions and the exports their own right.
 */
final class AdminRoutePermissionsTest extends TestCase
{
    private const SAMPLE_UUID = '0199c0de-0000-7000-8000-000000000001';

    private AdminRoutePermissions $routes;

    protected function setUp(): void
    {
        $this->routes = new AdminRoutePermissions();
    }

    public function testEveryAdministrationRouteHasAnEntryInTheTable(): void
    {
        $missing = [];
        $checked = 0;
        foreach (self::administrationRoutes() as [$class, $method, $path]) {
            $checked++;
            if ($this->routes->required($path, $method) === null) {
                $missing[] = $method . ' ' . $path . ' (' . $class . ')';
            }
        }

        self::assertGreaterThan(200, $checked, 'the handlers were found');
        self::assertSame([], $missing, "Routes without a right:\n" . implode("\n", $missing));
    }

    public function testReadsAskForViewAndWritesForManage(): void
    {
        self::assertSame(AdminPermission::USERS_VIEW, $this->routes->required('/admin/users', 'GET'));
        self::assertSame(AdminPermission::USERS_VIEW, $this->routes->required('/admin/api/users', 'HEAD'));
        self::assertSame(AdminPermission::USERS_MANAGE, $this->routes->required('/admin/api/users', 'POST'));
        self::assertSame(
            AdminPermission::USERS_MANAGE,
            $this->routes->required('/admin/api/users/' . self::SAMPLE_UUID, 'PATCH'),
        );
    }

    public function testTheDashboardIsTheExactPathOnly(): void
    {
        self::assertSame(AdminPermission::DASHBOARD_VIEW, $this->routes->required('/admin', 'GET'));
        self::assertSame(AdminPermission::DASHBOARD_VIEW, $this->routes->required('/admin/', 'GET'));
        self::assertNull($this->routes->required('/admin/nowhere', 'GET'), 'an unknown page is refused');
        self::assertNull($this->routes->required('/admin/api/nowhere', 'POST'));
    }

    public function testTheMostSpecificEntryWins(): void
    {
        self::assertSame(
            AdminPermission::ANALYTICS_VIEW,
            $this->routes->required('/admin/workspaces/' . self::SAMPLE_UUID . '/logs/usage', 'GET'),
            'usage logs belong to analytics although they sit under a workspace',
        );
        self::assertSame(
            AdminPermission::WORKSPACES_VIEW,
            $this->routes->required('/admin/workspaces/' . self::SAMPLE_UUID, 'GET'),
        );
        self::assertSame(AdminPermission::CATALOG_VIEW, $this->routes->required('/admin/settings/seeds/x', 'GET'));
        self::assertSame(AdminPermission::SETTINGS_VIEW, $this->routes->required('/admin/settings/general', 'GET'));
    }

    public function testSensitiveActionsHaveTheirOwnRight(): void
    {
        self::assertSame(
            AdminPermission::USERS_DELETE,
            $this->routes->required('/admin/api/users/' . self::SAMPLE_UUID, 'DELETE'),
        );
        self::assertSame(
            AdminPermission::PAYOUTS_APPROVE,
            $this->routes->required('/admin/api/payouts/' . self::SAMPLE_UUID, 'PATCH'),
        );
        self::assertSame(AdminPermission::AFFILIATES_VIEW, $this->routes->required('/admin/api/payouts', 'GET'));
        self::assertSame(AdminPermission::SYSTEM_UPDATE, $this->routes->required('/admin/api/update', 'POST'));
        self::assertSame(AdminPermission::SYSTEM_UPDATE, $this->routes->required('/admin/api/cache', 'DELETE'));
        self::assertSame(AdminPermission::SYSTEM_VIEW, $this->routes->required('/admin/update', 'GET'));
        self::assertSame(AdminPermission::ROLES_MANAGE, $this->routes->required('/admin/roles', 'GET'));
        self::assertSame(AdminPermission::ROLES_MANAGE, $this->routes->required('/admin/api/roles', 'POST'));
    }

    public function testSecretSettingsAskForTheirOwnRight(): void
    {
        self::assertSame(AdminPermission::SETTINGS_SECRETS, $this->routes->required('/admin/settings/openai', 'GET'));
        self::assertSame(
            AdminPermission::SETTINGS_SECRETS,
            $this->routes->required('/admin/settings/microsoft/certificates/sso', 'GET'),
        );
        self::assertSame(AdminPermission::SETTINGS_SECRETS, $this->routes->required('/admin/api/options/smtp', 'POST'));
        self::assertSame(
            AdminPermission::SETTINGS_SECRETS,
            $this->routes->required('/admin/api/options/llms/' . self::SAMPLE_UUID, 'DELETE'),
        );
        self::assertSame(AdminPermission::SETTINGS_MANAGE, $this->routes->required('/admin/api/options', 'POST'));
        self::assertSame(AdminPermission::SETTINGS_MANAGE, $this->routes->required('/admin/api/options/locale', 'POST'));
    }

    public function testExportsAreReadsAlthoughTheyArePosts(): void
    {
        self::assertSame(AdminPermission::ORDERS_VIEW, $this->routes->required('/admin/api/orders/export', 'POST'));
        self::assertSame(AdminPermission::USERS_VIEW, $this->routes->required('/admin/api/users/export', 'POST'));
        self::assertSame(
            AdminPermission::WORKSPACES_VIEW,
            $this->routes->required('/admin/api/workspaces/export', 'POST'),
        );
    }

    public function testEveryModuleOfTheCatalogueIsReachableFromTheTable(): void
    {
        $reached = [];
        foreach (self::administrationRoutes() as [, $method, $path]) {
            $permission = $this->routes->required($path, $method);
            if ($permission !== null) {
                $reached[explode('.', $permission->value)[1]] = true;
            }
        }
        foreach (AdminPermission::MODULES as $module) {
            self::assertArrayHasKey($module, $reached, 'no route leads to the module ' . $module);
        }
        self::assertSame('users', $this->routes->module('/admin/users/new'));
        self::assertNull($this->routes->module('/admin/nowhere'));
    }

    /**
     * Every concrete route of the administration: the class, the method and
     * a concrete path, route parameters replaced by a sample and every
     * alternative of a « [a|b:name] » segment listed.
     *
     * @return iterable<array{0: string, 1: string, 2: string}>
     */
    public static function administrationRoutes(): iterable
    {
        $directory = dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Admin';
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($directory) + 1, -4);
            $class = 'Presentation\\RequestHandlers\\Admin\\' . str_replace('/', '\\', $relative);
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || !$reflection->implementsInterface(RequestHandlerInterface::class)) {
                continue;
            }
            $prefix = self::prefix($reflection);
            foreach ($reflection->getAttributes(Route::class) as $attribute) {
                $route = $attribute->newInstance();
                foreach (self::expand($prefix . $route->path) as $path) {
                    yield [$class, $route->method->value, $path];
                }
            }
        }
    }

    /** @param ReflectionClass<object> $class */
    private static function prefix(ReflectionClass $class): string
    {
        $prefixes = [];
        for ($current = $class; $current !== false; $current = $current->getParentClass()) {
            foreach ($current->getAttributes(Path::class) as $attribute) {
                array_unshift($prefixes, $attribute->newInstance()->prefix);
            }
        }

        return implode('', $prefixes);
    }

    /** @return list<string> */
    private static function expand(string $route): array
    {
        $paths = [''];
        $tokens = preg_split('/(\[[^\]]*\]\??)/', $route, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        foreach ((array) $tokens as $token) {
            if ($token[0] !== '[') {
                $paths = array_map(static fn (string $path): string => $path . $token, $paths);
                continue;
            }
            $optional = str_ends_with($token, '?');
            $inner = trim(rtrim($token, '?'), '[]');
            $colon = strpos($inner, ':');
            $spec = $colon === false ? $inner : substr($inner, 0, $colon);
            $alternatives = match (true) {
                $spec === 'uuid' => [self::SAMPLE_UUID],
                in_array($spec, ['', '*', '.'], true) => ['sample'],
                default => explode('|', $spec),
            };
            if ($optional) {
                $alternatives[] = '';
            }
            $next = [];
            foreach ($paths as $path) {
                foreach ($alternatives as $alternative) {
                    $next[] = $path . $alternative;
                }
            }
            $paths = $next;
        }

        return array_values(array_unique(array_map(
            static fn (string $path): string => '/' . trim((string) preg_replace('#/+#', '/', $path), '/'),
            $paths,
        )));
    }
}
