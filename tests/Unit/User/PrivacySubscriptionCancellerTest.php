<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Repositories\SubscriptionRepositoryInterface;
use Billing\Domain\ValueObjects\ExternalId;
use Billing\Domain\ValueObjects\PaymentGateway;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use User\Infrastructure\Privacy\PrivacySubscriptionCanceller;

final class PrivacySubscriptionCancellerTest extends TestCase
{
    /** A plan with no payment gateway (free, or granted by an admin) is cancelled locally. */
    public function testSubscriptionWithoutGatewayIsCancelledWithoutCallingOne(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')
            ->willReturn([Uuid::uuid7()->getBytes()]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->expects($this->once())->method('flush');

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getCanceledAt')->willReturn(null);
        $subscription->method('getPaymentGateway')->willReturn(new PaymentGateway());
        $subscription->method('getExternalId')->willReturn(new ExternalId());
        $subscription->expects($this->once())->method('cancel');

        $repository = $this->createMock(SubscriptionRepositoryInterface::class);
        $repository->method('ofId')->willReturn($subscription);
        $gateways = $this->createMock(PaymentGatewayFactoryInterface::class);
        $gateways->expects($this->never())->method('create');

        $canceller = new PrivacySubscriptionCanceller($em, $repository, $gateways);

        $this->assertSame(1, $canceller->cancelForUserId(Uuid::uuid7()->getBytes()));
    }
}
