<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Ai\Infrastructure\Services\StabilityAi\Client;
use Ai\Infrastructure\Services\StabilityAi\ImageGeneratorService;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Recette #445, SD Ultra: something in `images` that is not an upload must be
 * refused before credits are reserved, never silently dropped (the request
 * would otherwise go out as plain text-to-image). Only HTTP is stubbed.
 */
final class StabilityUltraReferenceInputTest extends TestCase
{
    /** @return array<string,array{mixed}> */
    public static function notUploads(): array
    {
        return [
            'a stored value echoed back' => [['ref.png']],
            'a scalar instead of a list' => ['ref.png'],
        ];
    }

    /** @dataProvider notUploads */
    public function testWhatIsNotAnUploadIsRefusedBeforeAnyReservation(mixed $images): void
    {
        $sent = 0;
        $reserved = 0;

        $http = $this->createMock(ClientInterface::class);
        $http->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$sent): ResponseInterface {
                $sent++;
                throw new \LogicException('No request should leave.');
            },
        );
        $billing = $this->createMock(BillingService::class);
        $billing->method('reserve')->willReturnCallback(function () use (&$reserved): void {
            $reserved++;
        });

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([[
            'key' => 'stabilityai',
            'models' => [['key' => 'sd-ultra', 'type' => 'image', 'enabled' => true]],
        ]]);

        $service = new ImageGeneratorService(
            new Client(
                $http,
                new RequestFactory(),
                new StreamFactory(),
                new AuthenticatedProviderRequestPolicy(),
                '1.0.0',
                'test-key-not-real',
            ),
            new CostCalculator($registry, ['sd-ultra' => 8]),
            $this->createMock(CdnInterface::class),
            $registry,
            $billing,
            $this->createMock(EntityManagerInterface::class),
            true,
        );

        try {
            $service->generateImage(
                $this->createMock(WorkspaceEntity::class),
                $this->createMock(UserEntity::class),
                new Model('sd-ultra'),
                ['prompt' => 'a cat', 'images' => $images],
            );
            self::fail('A non-upload reference should have been refused.');
        } catch (DomainException) {
            self::assertSame(0, $sent);
            self::assertSame(0, $reserved);
        }
    }
}
