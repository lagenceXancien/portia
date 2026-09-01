<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use ArrayIterator;
use Option\Application\OptionSecretPolicy;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use Option\Infrastructure\OptionResolver;
use Option\Infrastructure\Security\OptionSecretCipher;
use Option\Infrastructure\Security\OptionPlaintextValueEditor;
use Option\Infrastructure\Security\OptionStorageCodec;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

final class OptionResolverTest extends TestCase
{
    public function testPreservesNativeScalarsAndConvertsStringScalars(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn(new ArrayIterator([
            new OptionEntity(
                new Key('types'),
                new Value((string) json_encode([
                    'native_false' => false,
                    'native_true' => true,
                    'native_integer' => 42,
                    'native_float' => 12.5,
                    'string_integer' => '7',
                    'string_float' => '3.25',
                    'string_true' => 'true',
                    'string_false' => 'false',
                    'list' => ['one', 'two'],
                    'text' => 'Avatawork',
                ], JSON_THROW_ON_ERROR))
            ),
        ]));

        $resolver = new OptionResolver(
            $dispatcher,
            new OptionStorageCodec(
                new OptionSecretPolicy(),
                new OptionSecretCipher(
                    InMemoryKeyEncryptionKeyProvider::oneVersion(),
                ),
                new OptionPlaintextValueEditor(),
                false,
            ),
        );

        self::assertFalse($resolver->resolve('option.types.native_false'));
        self::assertTrue($resolver->resolve('option.types.native_true'));
        self::assertSame(42, $resolver->resolve('option.types.native_integer'));
        self::assertSame(12.5, $resolver->resolve('option.types.native_float'));
        self::assertSame(7, $resolver->resolve('option.types.string_integer'));
        self::assertSame(3.25, $resolver->resolve('option.types.string_float'));
        self::assertTrue($resolver->resolve('option.types.string_true'));
        self::assertFalse($resolver->resolve('option.types.string_false'));
        self::assertSame(['one', 'two'], $resolver->resolve('option.types.list'));
        self::assertSame('Avatawork', $resolver->resolve('option.types.text'));
    }

    public function testStrictStorageVerificationNeverSwallowsRepositoryFailure(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->method('dispatch')
            ->willThrowException(new RuntimeException('database unavailable'));
        $resolver = new OptionResolver(
            $dispatcher,
            new OptionStorageCodec(
                new OptionSecretPolicy(),
                new OptionSecretCipher(
                    InMemoryKeyEncryptionKeyProvider::oneVersion(),
                ),
                new OptionPlaintextValueEditor(),
                false,
            ),
        );

        $this->expectException(RuntimeException::class);
        $resolver->verifyStorage();
    }
}
