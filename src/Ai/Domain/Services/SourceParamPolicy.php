<?php

declare(strict_types=1);

namespace Ai\Domain\Services;

/**
 * Which `source_*` generation params a caller may name, and which only the
 * server writes.
 *
 * A caller points at a source by its library id (`source_image_id`,
 * `source_video_id`, `source_audio_id`, ...). The server checks that id, then
 * writes the derived keys itself: `source_*_object_key`, `source_*_url`,
 * `source_*_filename`, `source_*_content_type`. The provider services read
 * those derived keys and trust them, so one that came from a client, a preset
 * or an agent would read a file no permission check ever looked at (R-A1).
 */
final class SourceParamPolicy
{
    private const PREFIXES = ['source_image_', 'source_video_', 'source_audio_'];

    /** What a caller may send: ids and the field each source goes to. */
    private const PUBLIC = [
        'source_image_id',
        'source_image_ids',
        'source_image_ids[]',
        'source_image_file_id',
        'source_image_file_ids',
        'source_image_file_ids[]',
        'source_image_target',
        'source_image_targets',
        'source_image_targets[]',
        'source_video_id',
        'source_video_target',
        'source_audio_id',
        'source_audio_target',
    ];

    public static function isServerOnly(string|int $key): bool
    {
        $key = strtolower(trim((string) $key));

        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return !in_array($key, self::PUBLIC, true);
            }
        }

        return false;
    }

    /**
     * Last line of defence, whoever built the command: a derived source key
     * (object key or URL) is only ever written next to the id it came from.
     * Without that id, nothing checked the file.
     *
     * @param array<array-key,mixed> $params
     */
    public static function assertDerivedKeysHaveTheirId(array $params): void
    {
        foreach (['image', 'video', 'audio'] as $kind) {
            $has = static fn(string $suffix): bool => trim(
                is_scalar($params["source_{$kind}_{$suffix}"] ?? null) ? (string) $params["source_{$kind}_{$suffix}"] : ''
            ) !== '';
            if (($has('object_key') || $has('url')) && !$has('id')) {
                throw new \Ai\Domain\Exceptions\DomainException(
                    'A source file must come from an authorized library item.'
                );
            }
        }
    }

    /**
     * @template T
     * @param array<array-key,T> $params
     * @return array<array-key,T>
     */
    public static function withoutServerOnly(array $params): array
    {
        return array_filter(
            $params,
            fn(string|int $key): bool => !self::isServerOnly($key),
            ARRAY_FILTER_USE_KEY
        );
    }
}
