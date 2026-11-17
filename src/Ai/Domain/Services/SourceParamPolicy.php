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
     * A URL on any other key (`video`, `image`, `references`, `mask`, ...) is
     * read by the provider services as that model's media input, with no
     * workspace check. Media inputs come as uploads or library ids, never as a
     * URL in the params. A prompt may contain a link; it is not a media input.
     */
    public static function carriesUrl(string|int $key, mixed $value): bool
    {
        if (str_contains(strtolower((string) $key), 'prompt')) {
            return false;
        }

        foreach (is_array($value) ? $value : [$value] as $item) {
            if (is_string($item) && preg_match('~^\s*(https?:|data:)\S*\s*$~i', $item) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Whether a client-, preset- or agent-supplied param must not reach the command. */
    public static function rejects(string|int $key, mixed $value): bool
    {
        return self::isServerOnly($key) || self::carriesUrl($key, $value);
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
            fn(mixed $value, string|int $key): bool => !self::rejects($key, $value),
            ARRAY_FILTER_USE_BOTH
        );
    }
}
