<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * C2-21 / US-005: the first start is one command. Run on a copy of the
 * template, it creates .env, generates the secrets once and never twice,
 * and stops before Docker while the first administrator is not configured.
 */
final class FirstStartContractTest extends TestCase
{
    private const SECRETS = [
        'JWT_TOKEN',
        'AUDIT_LOG_HMAC_KEYS',
        'BYOK_KEK_KEYRING',
        'DB_PASSWORD',
        'MYSQL_ROOT_PASSWORD',
    ];

    private string $directory = '';

    protected function setUp(): void
    {
        if (!is_executable($this->root() . '/scripts/first-start.sh')) {
            self::fail('scripts/first-start.sh must exist and be executable');
        }
        $this->directory = sys_get_temp_dir() . '/portia-first-start-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/scripts', 0700, true);
        copy($this->root() . '/.env.example', $this->directory . '/.env.example');
        copy($this->root() . '/scripts/first-start.sh', $this->directory . '/scripts/first-start.sh');
        $generator = '/scripts/generate-env-secrets.php';
        copy($this->root() . $generator, $this->directory . $generator);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    public function testTheFirstRunCreatesTheEnvironmentWithItsSecretsAndAsksForTheAdministrator(): void
    {
        $first = $this->execute();

        self::assertSame(2, $first['code'], $first['output']);
        self::assertStringContainsString('.env created from .env.example', $first['output']);
        self::assertStringContainsString('secrets generated once', $first['output']);
        self::assertStringContainsString('set ADMIN_EMAIL and ADMIN_PASSWORD', $first['output']);
        self::assertStringNotContainsString('docker compose', $first['output'], 'nothing is started');
        self::assertSame('600', substr(sprintf('%o', fileperms($this->directory . '/.env')), -3));
        foreach (self::SECRETS as $name) {
            self::assertNotSame('', $this->value($name), $name . ' was not generated');
        }
        $environment = (string) file_get_contents($this->directory . '/.env');

        $second = $this->execute();

        self::assertSame(2, $second['code']);
        self::assertStringNotContainsString('secrets generated', $second['output'], 'secrets are generated once');
        self::assertSame($environment, file_get_contents($this->directory . '/.env'), 'a second run changes nothing');
    }

    public function testAnEnvironmentWithSomeSecretsOnlyIsNeverCompleted(): void
    {
        $this->execute();
        $environment = (string) file_get_contents($this->directory . '/.env');
        $environment = preg_replace('/^DB_PASSWORD=.+$/m', 'DB_PASSWORD=', $environment);
        file_put_contents($this->directory . '/.env', $environment);

        $result = $this->execute();

        self::assertSame(2, $result['code']);
        self::assertStringContainsString('nothing is overwritten', $result['output']);
        self::assertSame($environment, file_get_contents($this->directory . '/.env'));
    }

    public function testTheProcedureOfTheReadmeIsTheCommand(): void
    {
        $readme = (string) file_get_contents($this->root() . '/README.md');

        self::assertStringContainsString('scripts/first-start.sh', $readme);
        self::assertStringContainsString('scripts/first-start.sh --production', $readme);
    }

    /** @return array{code: int, output: string} */
    private function execute(): array
    {
        $command = sprintf(
            'cd %s && PATH=%s bash scripts/first-start.sh --production 2>&1',
            escapeshellarg($this->directory),
            escapeshellarg((string) getenv('PATH')),
        );
        exec($command, $output, $code);

        return ['code' => $code, 'output' => implode("\n", $output)];
    }

    private function value(string $name): string
    {
        $lines = file($this->directory . '/.env', FILE_IGNORE_NEW_LINES) ?: [];
        $value = '';
        foreach ($lines as $line) {
            if (str_starts_with($line, $name . '=')) {
                $value = trim(substr($line, strlen($name) + 1), '"\'');
            }
        }

        return $value === '{}' ? '' : $value;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
