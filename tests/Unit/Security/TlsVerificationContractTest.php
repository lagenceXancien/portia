<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Security contract (US-033 / C-091, option 1): outgoing calls trust the
 * system certificate authorities and never switch certificate verification
 * off. No pinning, but no code path may accept an unverified peer either.
 */
final class TlsVerificationContractTest extends TestCase
{
    private const DIRECTORIES = ['src', 'bootstrap', 'config', 'helpers', 'scripts', 'extra/extensions'];

    /** Ways PHP, cURL, Guzzle and Symfony HttpClient turn verification off. */
    private const PATTERNS = [
        'cURL peer check off' => '/CURLOPT_SSL_VERIFYPEER\s*(?:=>|,)\s*(?:false|0)\b/i',
        'cURL host check off' => '/CURLOPT_SSL_VERIFYHOST\s*(?:=>|,)\s*(?:false|0)\b/i',
        'Guzzle verify off' => '/[\'"]verify[\'"]\s*=>\s*(?:false|0)\b/i',
        'Guzzle verify off (constant)' => '/RequestOptions::VERIFY\s*=>\s*(?:false|0)\b/i',
        'stream peer check off' => '/[\'"]verify_peer(?:_name)?[\'"]\s*=>\s*(?:false|0)\b/i',
        'self-signed allowed' => '/[\'"]allow_self_signed[\'"]\s*=>\s*(?:true|1)\b/i',
        'Laravel-style client' => '/->withoutVerifying\s*\(/i',
    ];

    public function testNoCodePathSwitchesCertificateVerificationOff(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        foreach (self::DIRECTORIES as $directory) {
            if (!is_dir($root . '/' . $directory)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS),
            );

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                $path = str_replace('\\', '/', $file->getPathname());
                if ($file->getExtension() !== 'php' || str_contains($path, '/vendor/')) {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                foreach (self::PATTERNS as $label => $pattern) {
                    if (preg_match($pattern, $code) === 1) {
                        $offenders[] = substr($path, strlen(str_replace('\\', '/', $root)) + 1) . ' (' . $label . ')';
                    }
                }
            }
        }

        self::assertSame([], $offenders, 'Certificate verification must stay on: ' . implode(', ', $offenders));
    }

    /** The patterns catch what they are meant to catch, so an empty result means something. */
    public function testPatternsRecogniseEachWayOfSwitchingVerificationOff(): void
    {
        $samples = [
            'cURL peer check off' => 'curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);',
            'cURL host check off' => '[CURLOPT_SSL_VERIFYHOST => 0]',
            'Guzzle verify off' => "new Client(['verify' => false]);",
            'Guzzle verify off (constant)' => '[RequestOptions::VERIFY => false]',
            'stream peer check off' => "['ssl' => ['verify_peer_name' => false]]",
            'self-signed allowed' => "['allow_self_signed' => true]",
            'Laravel-style client' => '$http->withoutVerifying()->get($url);',
        ];

        foreach (self::PATTERNS as $label => $pattern) {
            self::assertMatchesRegularExpression($pattern, $samples[$label], $label);
        }

        foreach (["['verify' => true]", 'CURLOPT_SSL_VERIFYPEER => true', "['verify_peer' => true]"] as $safe) {
            foreach (self::PATTERNS as $label => $pattern) {
                self::assertDoesNotMatchRegularExpression($pattern, $safe, $label . ' flags safe code: ' . $safe);
            }
        }
    }
}
