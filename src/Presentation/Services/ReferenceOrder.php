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

    /** More than the 16 library picks plus the files any model takes: a longer list is a mistake or an attack. */
    private const MAX_TOKENS = 64;

    /** @param array<string, list<array{string, int}>> $byField upload field => [kind, n] in order */
    private function __construct(private array $byField)
    {
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) one refusal per malformed form, read from top to bottom
     * @SuppressWarnings(PHPMD.NPathComplexity) same
     */
    public static function fromPayload(object $payload): self
    {
        $plain = $payload->reference_order ?? null;
        $bracketed = $payload->{'reference_order[]'} ?? null;
        if ($plain !== null && $bracketed !== null) {
            throw new UnprocessableEntityException(
                'Send the reference order once: either reference_order or reference_order[].',
                'reference_order',
            );
        }

        $raw = $plain ?? $bracketed;
        if ($raw === null || $raw === '' || $raw === []) {
            return new self([]);
        }

        $tokens = is_array($raw) ? array_values($raw) : [$raw];
        if (count($tokens) > self::MAX_TOKENS) {
            throw new UnprocessableEntityException(
                'The reference order lists too many references.',
                'reference_order',
            );
        }

        $byField = [];
        $seen = [];
        foreach ($tokens as $token) {
            if (!is_string($token) || preg_match(self::TOKEN, $token, $match) !== 1) {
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
            $byField[self::field($match[1])][] = [$match[2], (int) $match[3]];
        }

        return new self($byField);
    }

    /**
     * Where each reference of each upload field goes, checked against what
     * the request really carries. Needs counts only, so a bad order is known
     * before any library file is read.
     *
     * The fields come in the order the request handler has always walked
     * them: `images`, then the zones that have files, then the library-only
     * zones.
     *
     * @param array<string, int> $libraryCounts library picks per upload field
     * @param array<string, int> $fileCounts uploaded files per upload field
     * @return array<string, list<array{string, int}>> upload field => [kind, n] in final order
     */
    public function plan(array $libraryCounts, array $fileCounts): array
    {
        foreach (array_keys($this->byField) as $field) {
            if (!isset($libraryCounts[$field]) && !isset($fileCounts[$field])) {
                throw self::incomplete();
            }
        }

        $fields = array_values(array_unique([...array_keys($fileCounts), ...array_keys($libraryCounts)]));
        if (in_array('images', $fields, true)) {
            // `images` first, as `$cmd->image()` has always run before the other zones.
            $fields = ['images', ...array_values(array_diff($fields, ['images']))];
        }

        $plan = [];
        foreach ($fields as $field) {
            $library = $libraryCounts[$field] ?? 0;
            $files = $fileCounts[$field] ?? 0;
            $plan[$field] = isset($this->byField[$field])
                ? $this->checked($this->byField[$field], $library, $files)
                : [...self::slots('library', $library), ...self::slots('file', $files)];
        }

        return $plan;
    }

    /**
     * @param list<array{string, int}> $tokens
     * @return list<array{string, int}>
     */
    private function checked(array $tokens, int $library, int $files): array
    {
        if (count($tokens) !== $library + $files) {
            throw self::incomplete();
        }

        foreach ($tokens as [$kind, $position]) {
            if ($position >= ($kind === 'library' ? $library : $files)) {
                throw new UnprocessableEntityException(
                    'A reference order entry points at a reference that was not sent.',
                    'reference_order',
                );
            }
        }

        return $tokens;
    }

    /** @return list<array{string, int}> */
    private static function slots(string $kind, int $count): array
    {
        $slots = [];
        for ($position = 0; $position < $count; $position++) {
            $slots[] = [$kind, $position];
        }

        return $slots;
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
