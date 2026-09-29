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

    public function testNginxExecutesTheFrontControllerOnly(): void
    {
        $rules = $this->nginx();

        self::assertStringContainsString('location = /index.php {', $rules);
        self::assertSame(
            1,
            substr_count($rules, 'fastcgi_pass'),
            'PHP-FPM is reached from one location only',
        );
        self::assertMatchesRegularExpression('/location ~ \\\.php\$ \{\s+return 404;/', $rules);
    }

    public function testNginxTreatsUploadsAsNonExecutableData(): void
    {
        $rules = $this->nginx();
        $start = strpos($rules, 'location ^~ /uploads/ {');
        self::assertIsInt($start, 'the uploads location ends the search before any regex location');
        $uploads = substr($rules, $start, (int) strpos($rules, '# Cache static assets') - $start);

        self::assertStringContainsString('php[0-9]*|phps|phtml|phar', $uploads);
        self::assertStringContainsString('|html?|xhtml|svgz?|', $uploads);
        self::assertStringContainsString('return 403;', $uploads);
        self::assertStringContainsString('X-Content-Type-Options "nosniff" always', $uploads);
        self::assertStringContainsString('Cross-Origin-Resource-Policy "same-site" always', $uploads);
        self::assertStringNotContainsString('fastcgi_pass', $uploads);
    }

    private function nginx(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/docker/nginx.conf');
    }
}
