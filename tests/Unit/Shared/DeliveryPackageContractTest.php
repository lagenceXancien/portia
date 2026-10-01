<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * US-170: the delivery archives leave out secrets, user files, runtime
 * state and installed dependencies. The rules live in .gitattributes, so
 * "git archive" applies them without any script.
 */
final class DeliveryPackageContractTest extends TestCase
{
    private const EXCLUDED = [
        '.env', '.env.*', 'public/uploads/**', 'var/**', 'node_modules/', 'vendor/',
        '._*', '.DS_Store', 'empreinte_output/',
    ];

    private const KEPT = ['.env.example', 'public/uploads/.htaccess', 'var/.htaccess'];

    public function testEveryExclusionOfTheAuditPlanIsDeclared(): void
    {
        $rules = $this->rules();

        foreach (self::EXCLUDED as $pattern) {
            self::assertSame('export-ignore', $rules[$pattern] ?? null, $pattern . ' is not export-ignored');
        }
    }

    public function testTemplateAndWebServerRulesStayInTheArchive(): void
    {
        $rules = $this->rules();

        foreach (self::KEPT as $pattern) {
            self::assertSame('-export-ignore', $rules[$pattern] ?? null, $pattern . ' must stay in the archive');
        }
    }

    public function testNothingThatMustStayOutIsTracked(): void
    {
        $tracked = (string) file_get_contents($this->root() . '/.git/index');

        foreach (['/vendor/', '/node_modules/', '/.DS_Store', '/._'] as $fragment) {
            self::assertStringNotContainsString($fragment, $tracked, $fragment . ' is tracked by git');
        }
    }

    public function testArchiveScriptRefusesForbiddenContent(): void
    {
        $script = (string) file_get_contents($this->root() . '/scripts/release-archive.sh');

        self::assertTrue(is_executable($this->root() . '/scripts/release-archive.sh'));
        self::assertStringContainsString('git archive --format=tar.gz', $script);
        self::assertStringContainsString('git archive --format=zip', $script);
        self::assertStringContainsString('FORBIDDEN=', $script);
        self::assertStringContainsString('perimeter:core', $script);
    }

    /** @return array<string, string> Pattern to its last export attribute. */
    private function rules(): array
    {
        $rules = [];
        foreach (explode("\n", (string) file_get_contents($this->root() . '/.gitattributes')) as $line) {
            if (preg_match('/^(\S+)\s+(-?export-ignore)\s*$/', trim($line), $match) === 1) {
                $rules[$match[1]] = $match[2];
            }
        }

        return $rules;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
