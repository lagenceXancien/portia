<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Presentation\Commands\AlertOperatorsCommand;
use Shared\Infrastructure\Email\EmailService;
use Symfony\Component\Console\Tester\CommandTester;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class AlertOperatorsCommandTest extends TestCase
{
    public function testTheAlertGoesToTheAdminsWhoReceiveAlertsAndExtraAddresses(): void
    {
        $previous = $_ENV['OPS_ALERT_EMAIL'] ?? null;
        $_ENV['OPS_ALERT_EMAIL'] = 'ops@example.test, pas-une-adresse';
        // Admin roles, lot 4: the alert follows admin.alerts.receive, not the bare ADMIN flag.
        $admins = [
            $this->admin('admin@example.test', AdminRoleEntity::superAdministrator()),
            $this->admin('support@example.test', new AdminRoleEntity('Support', null, [AdminPermission::USERS_MANAGE])),
            $this->admin('ops@example.test', new AdminRoleEntity('Astreinte', null, [AdminPermission::ALERTS_RECEIVE])),
        ];
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($admins);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $mail = $this->createMock(EmailService::class);
        $mail->expects(self::once())->method('sendTextOrFail')->with(
            ['admin@example.test', 'ops@example.test'],
            self::stringContains('Sauvegarde en échec'),
            self::stringContains('Sauvegarde en échec')
        );

        try {
            $tester = new CommandTester(new AlertOperatorsCommand($em, $mail));
            self::assertSame(0, $tester->execute(['subject' => 'Sauvegarde en échec']));
        } finally {
            if ($previous === null) {
                unset($_ENV['OPS_ALERT_EMAIL']);
            } else {
                $_ENV['OPS_ALERT_EMAIL'] = $previous;
            }
        }
    }

    private function admin(string $email, AdminRoleEntity $role): UserEntity
    {
        $user = new UserEntity(new Email($email), new FirstName('Ops'), new LastName('Admin'));
        $user->setAdminRole($role);

        return $user;
    }
}
