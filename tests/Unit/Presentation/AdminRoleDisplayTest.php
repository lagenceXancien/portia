<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Application;
use Easy\Container\Container;
use Migrations\MySql\Version46810 as Catalogue;
use PHPUnit\Framework\TestCase;
use Presentation\Authorization\AdminAccess;
use Presentation\Authorization\AdminAccessExtension;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Shared\Infrastructure\Navigation\Helper;
use Shared\Infrastructure\Navigation\Registry;
use SplFileInfo;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

require_once dirname(__DIR__, 3) . '/migrations/mysql/Version46810.php';

/**
 * Admin roles, lot 2: the admin shows only what the role opens. The menu is
 * the real one, built by the navigation helper; the roles are the templates
 * of the migration.
 */
final class AdminRoleDisplayTest extends TestCase
{
    private const USER_PAGE = '/admin/users/0199c0de-0000-7000-8000-000000000001';

    private static ?Registry $navigation = null;

    public function testABillingAccountSeesOnlyItsSectionsOfTheMenu(): void
    {
        $html = $this->renderMenu($this->access('Facturation'));

        self::assertSame(
            [
                '/admin', '/admin/analytics', '/admin/plans', '/admin/orders', '/admin/subscriptions',
                '/admin/coupons', '/admin/affiliates', '/admin/affiliates/payouts', '/admin/users',
                '/admin/workspaces',
            ],
            $this->links($html),
            'Dashboard, Analytics, Billing, Affiliates and Accounts, as the spec says',
        );
        self::assertStringNotContainsString('admin.ai', $html, 'the AI section is empty, so it is gone');
        self::assertStringNotContainsString('admin.platform', $html);
    }

    public function testTheSuperAdministratorSeesTheWholeMenu(): void
    {
        $html = $this->renderMenu(new AdminAccess($this->user(AdminRoleEntity::superAdministrator())));

        foreach (['/admin/agents', '/admin/plans', '/admin/users', '/admin/roles', '/admin/settings', '/admin/update'] as $url) {
            self::assertContains($url, $this->links($html));
        }
        self::assertStringContainsString('admin.platform', $html);
    }

    public function testABillingAccountHasNoSaveButtonOnAUser(): void
    {
        $template = '{% if admin_can_write() %}SAVE{% endif %}|{% if admin_can("admin.users.delete") %}DELETE{% endif %}';

        self::assertSame('|', $this->renderString($template, $this->access('Facturation'), self::USER_PAGE));
        self::assertSame('SAVE|', $this->renderString($template, $this->access('Support'), self::USER_PAGE));
        self::assertSame(
            'SAVE|DELETE',
            $this->renderString($template, new AdminAccess($this->user(AdminRoleEntity::superAdministrator())), self::USER_PAGE),
        );
        self::assertSame('|', $this->renderString($template, null, self::USER_PAGE), 'a member gets nothing');
    }

    public function testTheAccessFollowsTheRouteTable(): void
    {
        $billing = $this->access('Facturation');

        self::assertTrue($billing->canOpen('admin/users'), 'menu links are written without the leading slash');
        self::assertFalse($billing->canWrite('/admin/users/new'));
        self::assertTrue($billing->canWrite('/admin/coupons/new'));
        self::assertFalse($billing->canOpen('/admin/settings/openai'), 'secret settings need their own right');
        self::assertFalse($billing->canOpen('/admin/page-added-tomorrow'));
        self::assertTrue($billing->can('admin.plans.manage'));
        self::assertTrue($billing->can('admin.users.view'), 'stored as such by the template');
        self::assertFalse($billing->can('admin.users.manage'));

        $super = new AdminAccess($this->user(AdminRoleEntity::superAdministrator()));
        self::assertTrue($super->canOpen('/admin/page-added-tomorrow'), 'the system role opens even what the table forgets');
        self::assertTrue($super->can(AdminPermission::USERS_DELETE->value));
    }

    /**
     * Every form button, « new » link and delete entry of the admin templates
     * sits behind a role check, so a template added later cannot show a
     * write button to a read-only role by mistake.
     */
    public function testEveryWriteControlOfTheAdminTemplatesChecksTheRole(): void
    {
        $root = dirname(__DIR__, 3) . '/resources/views/templates/admin';
        $unguarded = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ($file->getExtension() !== 'twig') {
                continue;
            }
            $lines = file($file->getPathname()) ?: [];
            foreach ($lines as $index => $line) {
                if (!$this->isWriteControl($line)) {
                    continue;
                }
                $before = $index > 0 ? $lines[$index - 1] : '';
                if (!str_contains($line, 'admin_can') && !str_contains($before, 'admin_can')) {
                    $unguarded[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($index + 1);
                }
            }
        }

        self::assertSame([], $unguarded, "Write controls without a role check:\n" . implode("\n", $unguarded));
    }

    private function isWriteControl(string $line): bool
    {
        $line = trim($line);

        return (str_starts_with($line, '<button') && str_contains($line, 'type="submit"'))
            || (str_starts_with($line, '<a ') && preg_match('#href="/?admin/[a-z/-]+/new"#', $line) === 1)
            || str_contains($line, "modal.open('delete-modal')")
            || (str_starts_with($line, '<form') && str_contains($line, '@submit.prevent='));
    }

    private function renderMenu(?AdminAccess $access): string
    {
        return $this->twig()->render('snippets/navigation.twig', [
            'nav' => self::navigation(),
            'view_namespace' => 'admin',
            'admin_access' => $access,
        ]);
    }

    private function renderString(string $template, ?AdminAccess $access, string $path): string
    {
        $twig = $this->twig(['inline' => $template]);

        return $twig->render('inline', ['admin_access' => $access, 'admin_path' => $path]);
    }

    /** @param array<string, string> $inline */
    private function twig(array $inline = []): Environment
    {
        $files = new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views');
        $twig = new Environment(new ChainLoader([new ArrayLoader($inline), $files]));
        $twig->addFunction(new TwigFunction('__', static fn (string $message): string => $message));
        $twig->addFunction(new TwigFunction('p__', static fn (string $context, string $message): string => $message));
        // Read by the app side of the menu, compiled even when the admin side renders.
        $twig->addFunction(new TwigFunction('agents_enabled', static fn (): bool => false));
        $twig->addExtension(new AdminAccessExtension());

        return $twig;
    }

    /** @return list<string> The admin links of the menu, in order. */
    private function links(string $html): array
    {
        preg_match_all('#<a href="(/admin[^"]*)"#', $html, $matches);

        return $matches[1];
    }

    private static function navigation(): Registry
    {
        // The helper reads options through the application; none is set here.
        return self::$navigation ??= new Registry(new Helper(new Application(new Container())));
    }

    private function access(string $template): AdminAccess
    {
        $role = new AdminRoleEntity(
            $template,
            null,
            array_map(AdminPermission::from(...), Catalogue::permissions($template)),
        );

        return new AdminAccess($this->user($role));
    }

    private function user(AdminRoleEntity $role): UserEntity
    {
        $user = new UserEntity(new Email('display@example.test'), new FirstName('Dis'), new LastName('Play'));
        $user->setAdminRole($role);

        return $user;
    }
}
