<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Security;

use JsonException;
use RuntimeException;

final class CertificateKeyringLoader
{
    /** @return array<string,array{private_key_b64:string,certificate_b64:string}> */
    public function load(string $prefix): array
    {
        $encoded = trim((string) env($prefix . '_CERTIFICATE_KEYRING', ''));
        if ($encoded === '') {
            $path = trim((string) env($prefix . '_CERTIFICATE_KEYRING_FILE', ''));
            if ($path === '' || !is_file($path) || !is_readable($path)) {
                throw new RuntimeException('The Microsoft certificate keyring is unavailable.');
            }
            $encoded = (string) file_get_contents($path);
        }

        try {
            $decoded = json_decode($encoded, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The Microsoft certificate keyring is invalid.',
                previous: $exception,
            );
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('The Microsoft certificate keyring is invalid.');
        }

        $keyring = [];
        foreach ($decoded as $version => $entry) {
            $normalizedVersion = (string) $version;
            if (
                $normalizedVersion === ''
                || !is_array($entry)
                || !is_string($entry['private_key_b64'] ?? null)
                || !is_string($entry['certificate_b64'] ?? null)
            ) {
                throw new RuntimeException('The Microsoft certificate keyring contains an invalid entry.');
            }
            $keyring[$normalizedVersion] = [
                'private_key_b64' => $entry['private_key_b64'],
                'certificate_b64' => $entry['certificate_b64'],
            ];
        }

        return $keyring;
    }
}
