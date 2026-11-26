<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Option\Application\Commands\SaveOptionCommand;
use Option\Application\OptionSecretPolicy;
use Option\Application\SmtpOptionSecretPreserver;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Admin\Api\Options\MicrosoftOptions;
use Presentation\RequestHandlers\Admin\Api\Options\SaveOptionsRequestHandler;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;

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

    public function testBillingUsageOptionsAreNormalizedBeforeSaving(): void
    {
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
            sys_get_temp_dir()
        );

        $response = $handler->handle(
            (new ServerRequest())->withParsedBody([
                'billing' => [
                    'usage_mode' => 'session',
                    'session_hours' => '6',
                    'credits_per_currency' => '2.5',
                ],
            ])
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertCount(1, $dispatched);

        $billing = json_decode(
            $dispatched[0]->value->value ?? '',
            true,
            flags: JSON_THROW_ON_ERROR
        );

        self::assertSame('session', $billing['usage_mode'] ?? null);
        self::assertSame(6, $billing['session_hours'] ?? null);
        self::assertSame(2.5, $billing['credits_per_currency'] ?? null);
    }

    /**
     * @dataProvider invalidBillingUsageOptionsProvider
     */
    public function testInvalidBillingUsageOptionsAreRejected(array $billing): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $optionResolver = $this->createMock(OptionResolver::class);
        $optionResolver->method('getOptionMap')->willReturn(['option' => []]);

        $handler = new SaveOptionsRequestHandler(
            $dispatcher,
            new SmtpOptionSecretPreserver(
                $optionResolver,
                new OptionSecretPolicy()
            ),
            sys_get_temp_dir(),
            sys_get_temp_dir()
        );

        $this->expectException(UnprocessableEntityException::class);
        $handler->handle(
            (new ServerRequest())->withParsedBody(['billing' => $billing])
        );
    }

    public static function invalidBillingUsageOptionsProvider(): iterable
    {
        yield 'unknown mode' => [['usage_mode' => 'metered']];
        yield 'zero-hour session' => [['session_hours' => 0]];
        yield 'session longer than one day' => [['session_hours' => 25]];
        yield 'zero currency rate' => [['credits_per_currency' => 0]];
        yield 'non-numeric currency rate' => [['credits_per_currency' => 'free']];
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

            // Writing SMTP asks for the secrets right (admin roles, lot 1).
            $actor = new UserEntity(new Email('root@example.test'), new FirstName('Root'), new LastName('Admin'));
            $actor->setAdminRole(AdminRoleEntity::superAdministrator());
            $handler->handle(
                (new ServerRequest())->withAttribute(UserEntity::class, $actor)->withParsedBody([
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

    public function testUploadedOptionUsesTheSniffedWhitelistedExtension(): void
    {
        $root = sys_get_temp_dir() . '/avatawork-option-upload-' . bin2hex(random_bytes(4));
        $uploads = $root . '/uploads';
        mkdir($root);
        mkdir($uploads);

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

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lE'
            . 'QVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        self::assertIsString($png);

        $upload = new UploadedFile(
            (new StreamFactory())->createStream($png),
            strlen($png),
            UPLOAD_ERR_OK,
            'branding.php',
            'application/octet-stream'
        );

        $handler = new SaveOptionsRequestHandler(
            $dispatcher,
            new SmtpOptionSecretPreserver(
                $optionResolver,
                new OptionSecretPolicy()
            ),
            $uploads,
            $root,
            new ImageUploadHelper()
        );

        try {
            $response = $handler->handle(
                (new ServerRequest())
                    ->withParsedBody([])
                    ->withUploadedFiles(['branding' => ['logo' => $upload]])
            );

            $saved = glob($uploads . '/*') ?: [];
            self::assertSame(204, $response->getStatusCode());
            self::assertCount(1, $saved);
            self::assertSame('png', pathinfo($saved[0], PATHINFO_EXTENSION));
            self::assertStringNotContainsString('.php', basename($saved[0]));
            self::assertCount(1, $dispatched);
            self::assertStringContainsString('.png', $dispatched[0]->value->value ?? '');
        } finally {
            foreach (glob($uploads . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($uploads);
            @rmdir($root);
        }
    }

    // Microsoft switches in the admin (22/10): what the form does not send is decided server side.

    public function testMicrosoftAllOffSavesWithoutAnyIdentifier(): void
    {
        $saved = $this->saveMicrosoft(['sso' => ['is_enabled' => '0', 'client_id' => ''], 'graph' => ['is_enabled' => '0']]);

        self::assertFalse($saved['sso']['is_enabled']);
        self::assertFalse($saved['graph']['is_enabled']);
        self::assertSame('', $saved['sso']['client_id']);
    }

    public function testMicrosoftSignInAloneNeedsItsClientId(): void
    {
        $this->expectException(UnprocessableEntityException::class);
        $this->saveMicrosoft(['sso' => ['is_enabled' => '1', 'client_id' => ' '], 'graph' => ['is_enabled' => '0']]);
    }

    public function testSharePointStillRefusesTwoIdenticalApps(): void
    {
        $this->expectException(UnprocessableEntityException::class);
        $this->saveMicrosoft([
            'sso' => ['is_enabled' => '1', 'client_id' => '11111111-1111-4111-8111-111111111111'],
            'graph' => [
                'is_enabled' => '1',
                'delegated' => ['client_id' => '22222222-2222-4222-8222-222222222222'],
                'service' => ['client_id' => '22222222-2222-4222-8222-222222222222'],
            ],
        ]);
    }

    public function testTheSignInButtonFollowsTheSignInSwitch(): void
    {
        $saved = $this->saveMicrosoft(['sso' => ['is_enabled' => '0', 'login_v2_enabled' => '1', 'client_id' => '']]);

        self::assertFalse($saved['sso']['login_v2_enabled']);
    }

    public function testTheRedirectUriIsTheHostsWhateverTheFormSends(): void
    {
        $saved = $this->saveMicrosoft([
            'sso' => ['is_enabled' => '0'],
            'graph' => ['is_enabled' => '0', 'delegated' => ['redirect_uri' => 'https://evil.example/microsoft/graph/callback']],
        ]);

        self::assertSame('https://portia.example.test/microsoft/graph/callback', $saved['graph']['delegated']['redirect_uri']);
    }

    public function testTheLegacySessionFlagKeepsItsSavedValueWhenNotSent(): void
    {
        $saved = $this->saveMicrosoft(['sso' => ['is_enabled' => '0']], new MicrosoftOptions(false, false));

        self::assertFalse($saved['sso']['workspace_session_legacy']);
    }

    public function testAnAdminWithoutAPasswordCannotTurnMicrosoftSignInOff(): void
    {
        $admin = new UserEntity(new Email('admin@example.test'), new FirstName('Ada'), new LastName('Min'));
        $admin->setAdminRole(AdminRoleEntity::superAdministrator());

        try {
            $this->saveMicrosoft(['sso' => ['is_enabled' => '0']], new MicrosoftOptions(true), $admin);
            self::fail('the admin locked themselves out');
        } catch (HttpException $refused) {
            self::assertSame(422, $refused->statusCode->value);
            self::assertSame('admin_needs_password', $refused->errorCode);
        }

        $admin->setPassword(new Password('Correct-Horse-Battery-42'));
        $saved = $this->saveMicrosoft(['sso' => ['is_enabled' => '0']], new MicrosoftOptions(true), $admin);
        self::assertFalse($saved['sso']['is_enabled']);
    }

    /**
     * Saves the microsoft option as the page posts it and returns what was written.
     *
     * @param array<string, mixed> $microsoft
     * @return array<string, mixed>
     */
    private function saveMicrosoft(array $microsoft, ?MicrosoftOptions $options = null, ?UserEntity $actor = null): array
    {
        $dispatched = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $command) use (&$dispatched): null {
            $dispatched[] = $command;
            return null;
        });
        $optionResolver = $this->createMock(OptionResolver::class);
        $optionResolver->method('getOptionMap')->willReturn(['option' => []]);
        $handler = new SaveOptionsRequestHandler(
            $dispatcher,
            new SmtpOptionSecretPreserver($optionResolver, new OptionSecretPolicy()),
            sys_get_temp_dir(),
            sys_get_temp_dir(),
            null,
            $options ?? new MicrosoftOptions(),
        );
        $request = (new ServerRequest([], [], 'https://portia.example.test/admin/api/options', 'POST'))
            ->withParsedBody(['microsoft' => $microsoft]);
        // The microsoft group carries secrets: saving it takes that right (admin roles, #634).
        if ($actor === null) {
            $actor = new UserEntity(new Email('root@example.test'), new FirstName('Root'), new LastName('Admin'));
            $actor->setAdminRole(AdminRoleEntity::superAdministrator());
            $actor->setPassword(new Password('Correct-Horse-Battery-42'));
        }
        $request = $request->withAttribute(UserEntity::class, $actor);

        self::assertSame(204, $handler->handle($request)->getStatusCode());
        foreach ($dispatched as $command) {
            if ($command instanceof SaveOptionCommand && $command->key->value === 'microsoft') {
                return json_decode((string) $command->value->value, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        self::fail('the microsoft option was not saved');
    }
}
