<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Laminas\Diactoros\ServerRequest;
use Option\Application\Commands\SaveOptionCommand;
use Option\Application\OptionSecretPolicy;
use Option\Application\SmtpOptionSecretPreserver;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Admin\Api\Options\SaveOptionsRequestHandler;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class SaveOptionsRequestHandlerTest extends TestCase
{
    public function testSavingCoachOptionsDoesNotParseEnvWhenEnvPayloadIsAbsent(): void
    {
        $root = sys_get_temp_dir() . '/avatawork-options-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/.env', "\xEF\xBB\xBF# ENVIRONMENT\nDEBUG=0\n");

        $dispatched = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->method('dispatch')
            ->willReturnCallback(function (object $command) use (&$dispatched): null {
                $dispatched[] = $command;
                return null;
            });
        $optionResolver = $this->createMock(OptionResolver::class);
        $optionResolver->method('getOptionMap')->willReturn(['option' => []]);

        $handler = new SaveOptionsRequestHandler(
            $dispatcher,
            new SmtpOptionSecretPreserver(
                $optionResolver,
                new OptionSecretPolicy()
            ),
            sys_get_temp_dir(),
            $root
        );

        try {
            $response = $handler->handle(
                (new ServerRequest())->withParsedBody([
                    'features' => (object) [
                        'coach' => (object) [
                            'is_enabled' => ['0', '1'],
                            'runtime_assistant_enabled' => ['0', '1'],
                            'default_schedule_days' => ['__none', 'monday', 'friday'],
                            'default_allowed_source_types' => ['__none', 'document', 'task'],
                        ],
                    ],
                    'progression' => [
                        'model' => 'openrouter/google/gemini-3.1-flash-lite-preview',
                        'speech_model' => '',
                        'transcription_model' => '',
                    ],
                ])
            );
        } finally {
            @unlink($root . '/.env');
            @rmdir($root);
        }

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(2, $dispatched);
        self::assertContainsOnlyInstancesOf(SaveOptionCommand::class, $dispatched);

        $features = json_decode($dispatched[0]->value->value ?? '', true);

        self::assertSame(true, $features['coach']['is_enabled'] ?? null);
        self::assertSame(true, $features['coach']['runtime_assistant_enabled'] ?? null);
        self::assertSame(['monday', 'friday'], $features['coach']['default_schedule_days'] ?? null);
        self::assertSame(['document', 'task'], $features['coach']['default_allowed_source_types'] ?? null);
    }

    public function testSavingModeChangePreservesBothNestedPaymentSecrets(): void
    {
        $root = sys_get_temp_dir() . '/avatawork-options-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/.env', "DEBUG=0\n");

        $dispatched = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->method('dispatch')
            ->willReturnCallback(function (object $command) use (&$dispatched): null {
                $dispatched[] = $command;
                return null;
            });

        $optionResolver = $this->createMock(OptionResolver::class);
        $optionResolver->method('getOptionMap')->willReturn([
            'option' => [
                'stripe' => [
                    'mode' => 'test',
                    'test' => [
                        'secret_key' => 'sk_test_current',
                        'webhook_secret' => 'whsec_test_current',
                    ],
                    'live' => [
                        'secret_key' => 'sk_live_current',
                        'webhook_secret' => 'whsec_live_current',
                    ],
                ],
            ],
        ]);

        $handler = new SaveOptionsRequestHandler(
            $dispatcher,
            new SmtpOptionSecretPreserver(
                $optionResolver,
                new OptionSecretPolicy()
            ),
            sys_get_temp_dir(),
            $root
        );

        try {
            $response = $handler->handle(
                (new ServerRequest())->withParsedBody([
                    'stripe' => [
                        'mode' => 'live',
                        'test' => [
                            'secret_key' => OptionSecretPolicy::SENTINEL,
                            'webhook_secret' => OptionSecretPolicy::SENTINEL,
                            'publishable_key' => 'pk_test_current',
                        ],
                        'live' => [
                            'secret_key' => OptionSecretPolicy::SENTINEL,
                            'webhook_secret' => OptionSecretPolicy::SENTINEL,
                            'publishable_key' => 'pk_live_current',
                        ],
                    ],
                ])
            );
        } finally {
            @unlink($root . '/.env');
            @rmdir($root);
        }

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(1, $dispatched);
        self::assertInstanceOf(SaveOptionCommand::class, $dispatched[0]);

        $stripe = json_decode($dispatched[0]->value->value ?? '', true);
        self::assertSame('live', $stripe['mode'] ?? null);
        self::assertSame('sk_test_current', $stripe['test']['secret_key'] ?? null);
        self::assertSame('sk_live_current', $stripe['live']['secret_key'] ?? null);
        self::assertSame(
            'whsec_test_current',
            $stripe['test']['webhook_secret'] ?? null
        );
        self::assertSame(
            'whsec_live_current',
            $stripe['live']['webhook_secret'] ?? null
        );
        self::assertStringNotContainsString(
            OptionSecretPolicy::SENTINEL,
            $dispatched[0]->value->value ?? ''
        );
    }

    public function testGenericRouteRejectsSmtpSecretReuseAcrossEndpoints(): void
    {
        $root = sys_get_temp_dir() . '/avatawork-options-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/.env', "DEBUG=0\n");

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $optionResolver = $this->createMock(OptionResolver::class);
        $optionResolver->method('getOptionMap')->willReturn([
            'option' => [
                'smtp' => [
                    'host' => 'smtp.current.example',
                    'port' => 587,
                    'username' => 'mailer@example.com',
                    'password' => 'current-secret',
                ],
            ],
        ]);

        $handler = new SaveOptionsRequestHandler(
            $dispatcher,
            new SmtpOptionSecretPreserver(
                $optionResolver,
                new OptionSecretPolicy()
            ),
            sys_get_temp_dir(),
            $root
        );

        try {
            $this->expectException(UnprocessableEntityException::class);

            $handler->handle(
                (new ServerRequest())->withParsedBody([
                    'smtp' => [
                        'host' => 'smtp.attacker.example',
                        'port' => 587,
                        'username' => 'mailer@example.com',
                        'password' => OptionSecretPolicy::SENTINEL,
                    ],
                ])
            );
        } finally {
            @unlink($root . '/.env');
            @rmdir($root);
        }
    }
}
