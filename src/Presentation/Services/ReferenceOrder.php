<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\Exceptions\UnprocessableEntityException;

/**
 * The order of the reference images of an Image Studio request when it mixes
 * library picks and uploaded files.
 *
 * A library pick travels as `source_image_ids[]` + `source_image_targets[]`,
 * a file as `images[]` / `media_<key>[]`: two lists the server cannot
 * interleave by itself. The optional `reference_order[]` field gives the
 * interleaving, one token per reference, in the order the user arranged:
 *
 *   `<zone>:library:<n>`  the n-th library pick sent to that zone
 *   `<zone>:file:<n>`     the n-th file sent to that zone
 *
 * `<zone>` is `images` or `media:<key>`, the same names as
 * `source_image_targets[]`; `n` counts from 0 within the zone, in the order
 * the picks or the files were sent. A zone named in the order must be fully
 * covered, each reference exactly once; a zone it does not name keeps the
 * default (library picks, then files). Without the field nothing changes.
 */
final class ReferenceOrder
{
    private const TOKEN = '/^(images|media:[a-zA-Z0-9_-]+):(library|file):(0|[1-9][0-9]{0,5})$/D';

    /** @param array<string, list<array{string, int}>> $byField upload field => [kind, n] in order */
    private function __construct(private array $byField)
    {
    }

    public static function fromPayload(object $payload): self
    {
        $raw = $payload->reference_order ?? ($payload->{'reference_order[]'} ?? null);
        if ($raw === null || $raw === '' || $raw === []) {
            return new self([]);
        }

        $byField = [];
        $seen = [];
        foreach (is_array($raw) ? array_values($raw) : [$raw] as $token) {
            if (!is_string($token) || preg_match(self::TOKEN, $token, $m) !== 1) {
                throw new UnprocessableEntityException(
                    'A reference order entry must look like images:library:0 or media:<key>:file:1.',
                    'reference_order',
                );
            }

            if (isset($seen[$token])) {
                throw new UnprocessableEntityException(
                    'A reference order entry is listed twice.',
                    'reference_order',
                );
            }

            $seen[$token] = true;
            $byField[self::field($m[1])][] = [$m[2], (int) $m[3]];
        }

        return new self($byField);
    }

    /**
     * @param array<string, list<mixed>> $library library picks per upload field
     * @param array<string, list<mixed>> $files uploaded files per upload field
     * @return array<string, list<mixed>> every reference per upload field, in its final order
     */
    public function merge(array $library, array $files): array
    {
        foreach (array_keys($this->byField) as $field) {
            if (!isset($library[$field]) && !isset($files[$field])) {
                throw self::incomplete();
            }
        }

        $merged = [];
        foreach (array_unique(array_merge(array_keys($files), array_keys($library))) as $field) {
            $lib = $library[$field] ?? [];
            $up = $files[$field] ?? [];
            $merged[$field] = isset($this->byField[$field])
                ? $this->arrange($this->byField[$field], $lib, $up)
                : array_merge($lib, $up);
        }

        return $merged;
    }

    /**
     * @param list<array{string, int}> $tokens
     * @param list<mixed> $library
     * @param list<mixed> $files
     * @return list<mixed>
     */
    private function arrange(array $tokens, array $library, array $files): array
    {
        if (count($tokens) !== count($library) + count($files)) {
            throw self::incomplete();
        }

        $ordered = [];
        foreach ($tokens as [$kind, $n]) {
            $source = $kind === 'library' ? $library : $files;
            if (!array_key_exists($n, $source)) {
                throw new UnprocessableEntityException(
                    'A reference order entry points at a reference that was not sent.',
                    'reference_order',
                );
            }

            $ordered[] = $source[$n];
        }

        return $ordered;
    }

    private static function incomplete(): UnprocessableEntityException
    {
        return new UnprocessableEntityException(
            'The reference order must list every reference of the zones it names.',
            'reference_order',
        );
    }

    private static function field(string $zone): string
    {
        return $zone === 'images' ? 'images' : 'media_' . substr($zone, strlen('media:'));
    }
}
