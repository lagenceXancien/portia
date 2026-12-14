<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\ProviderAlerts;
use ArrayIterator;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;

final class ProviderAlertsTest extends TestCase
{
    public function testAdminsAreWarnedOncePerCrossingAndAgainWhenItGetsWorse(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE `option` (id BLOB, created_at TEXT, updated_at TEXT, `key` TEXT, value TEXT)');

        $admin = $this->createMock(UserEntity::class);
        $admin->method('getEmail')->willReturn(new Email('admin@example.test'));
        $admin->method('getLanguage')->willReturn(new \User\Domain\ValueObjects\Language('fr-FR'));
        $admin->method('canAdmin')->willReturnCallback(fn (AdminPermission $right) => $right === AdminPermission::ALERTS_RECEIVE);
        // An admin whose role does not receive the alerts (admin roles, lot 4).
        $support = $this->createMock(UserEntity::class);
        $support->method('getEmail')->willReturn(new Email('support@example.test'));
        $support->method('canAdmin')->willReturn(false);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('filterByRole')->willReturnSelf();
        $users->method('getIterator')->willReturnCallback(fn () => new ArrayIterator([$admin, $support]));
        $sent = [];
        $email = $this->createMock(EmailService::class);
        $email->method('sendTemplate')->willReturnCallback(function ($to, $template, $data) use (&$sent) {
            self::assertSame('admin@example.test', $to, 'only the role that receives the alerts');
            $sent[] = [$data['provider'], $data['exhausted']];
        });

        $alerts = new ProviderAlerts($db, $users, $email, new CanonicalPublicUrl('example.test'));

        $alerts->exhausted('fal', 'User is locked. Reason: Exhausted balance.');
        $alerts->exhausted('fal', 'User is locked. Reason: Exhausted balance.');
        self::assertSame([['fal.ai', true]], $sent, 'one e-mail for one crossing');
        self::assertSame('exhausted', $alerts->all()['fal']['status']);

        // Topped up and read above the threshold: the alert is rearmed, then low, then empty again.
        $alerts->balance('fal', 50, 'USD', 20);
        self::assertSame('ok', $alerts->all()['fal']['status']);
        $alerts->balance('fal', 12, 'USD', 20);
        $alerts->balance('fal', 11, 'USD', 20);
        $alerts->balance('fal', 0, 'USD', 20);
        self::assertSame([['fal.ai', true], ['fal.ai', false], ['fal.ai', true]], $sent);

        // A balance that cannot be read keeps the status; an admin's word clears it.
        $alerts->unreadable('fal', 'no admin key');
        self::assertSame('exhausted', $alerts->all()['fal']['status']);
        $alerts->recharged('fal');
        self::assertSame('ok', $alerts->all()['fal']['status']);

        // A request served again clears an alert raised by a refusal, and changes nothing otherwise.
        $alerts->exhausted('fal', 'User is locked. Reason: Exhausted balance.');
        $alerts->answered('fal');
        self::assertSame('ok', $alerts->all()['fal']['status']);
        $alerts->answered('fal');
        self::assertSame('ok', $alerts->all()['fal']['status']);

        // Unknown providers are ignored.
        $alerts->exhausted('nobody');
        self::assertArrayNotHasKey('nobody', $alerts->all());
        self::assertCount(4, $sent);
    }
}
