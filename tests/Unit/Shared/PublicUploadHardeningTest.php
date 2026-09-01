<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

final class PublicUploadHardeningTest extends TestCase
{
    public function testApacheTreatsUploadsAsNonExecutableData(): void
    {
        $rules = file_get_contents(
            dirname(__DIR__, 3) . '/public/uploads/.htaccess'
        );
        self::assertIsString($rules);

        self::assertStringContainsString('Options -Indexes -ExecCGI', $rules);
        self::assertStringContainsString('|svgz?|', $rules);
        self::assertStringContainsString('php(?:[0-9]+)?', $rules);
        self::assertStringContainsString(
            'X-Content-Type-Options "nosniff"',
            $rules
        );
        self::assertStringContainsString(
            'Cross-Origin-Resource-Policy "same-site"',
            $rules
        );
        self::assertStringNotContainsString(
            'Access-Control-Allow-Origin "*"',
            $rules
        );
    }
}
