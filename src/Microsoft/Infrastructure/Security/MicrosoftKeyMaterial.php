<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Security;

use RuntimeException;

/**
 * Certificate and keyring files for the three Microsoft applications, shared
 * by the local preparation and the production certificates commands. Private
 * keys are written to disk only, never printed.
 */
final class MicrosoftKeyMaterial
{
    /** @return array{string,string} private key PEM, certificate PEM */
    public static function certificate(string $commonName, int $days): array
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $localConfig = dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf';
        if (is_file($localConfig)) {
            $options['config'] = $localConfig;
        }
        $key = openssl_pkey_new($options);
        $csr = $key === false ? false : openssl_csr_new(['commonName' => $commonName], $key, $options);
        $certificate = $csr === false || $key === false
            ? false
            : openssl_csr_sign($csr, null, $key, $days, $options);
        if (
            $key === false
            || $certificate === false
            || !openssl_pkey_export($key, $privateKey, null, $options)
            || !openssl_x509_export($certificate, $certificatePem)
        ) {
            throw new RuntimeException('Unable to generate a Microsoft certificate.');
        }

        return [$privateKey, $certificatePem];
    }

    /** Expiry of a keyring entry's certificate, null when unreadable. */
    public static function expiresAt(string $certificateB64): ?\DateTimeImmutable
    {
        $decoded = base64_decode($certificateB64, true);
        if ($decoded === false) {
            return null;
        }
        $pem = str_contains($decoded, 'BEGIN CERTIFICATE')
            ? $decoded
            : "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($decoded), 64, "\n") . "-----END CERTIFICATE-----\n";
        $parsed = openssl_x509_parse($pem);

        return is_array($parsed) && isset($parsed['validTo_time_t'])
            ? (new \DateTimeImmutable())->setTimestamp((int) $parsed['validTo_time_t'])
            : null;
    }

    public static function writeSecret(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to store Microsoft key material.');
        }
        @chmod($path, 0600);
    }

    /** @param array<string,string> $updates */
    public static function updateEnvironment(string $rootDir, array $updates): void
    {
        $path = $rootDir . '/.env';
        $contents = is_file($path) ? (string) file_get_contents($path) : '';
        foreach ($updates as $key => $value) {
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], str_replace('\\', '/', $value));
            $line = $key . '="' . $escaped . '"';
            $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
            if (preg_match($pattern, $contents) === 1) {
                $contents = (string) preg_replace($pattern, $line, $contents, 1);
            } else {
                $contents = rtrim($contents) . PHP_EOL . $line . PHP_EOL;
            }
        }
        if (file_put_contents($path, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to update the environment file.');
        }
    }
}
