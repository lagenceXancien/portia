<?php

declare(strict_types=1);

namespace Presentation\Services;

use Shared\Infrastructure\FileSystem\CdnInterface;

/**
 * Signs the stored file URLs found in content that is about to be shown on a
 * public page (US-072). Content saved by the editor keeps the plain
 * application URL of each file; a visitor without a session needs a URL
 * signed for the time of the visit.
 */
class StoredFileUrlRewriter
{
    /** A visitor keeps a shared page open longer than an API caller. */
    public const VISIT_TTL = 3600;

    public function __construct(
        private CdnInterface $cdn,
    ) {
    }

    /**
     * @template T
     * @param T $content
     * @return T
     */
    public function sign(mixed $content, int $ttl = self::VISIT_TTL): mixed
    {
        if (is_array($content)) {
            return array_map(fn (mixed $value): mixed => $this->sign($value, $ttl), $content);
        }

        if (!is_string($content)) {
            return $content;
        }

        $key = $this->objectKey($content);

        return $key === null ? $content : (string) $this->cdn->getTemporaryUrl($key, $ttl);
    }

    /** Object key when the value is the URL of a stored file, null otherwise. */
    private function objectKey(string $value): ?string
    {
        $base = (string) $this->cdn->getUrl('');
        if ($base === '' || !str_starts_with($value, $base)) {
            return null;
        }

        $key = rawurldecode((string) strtok(substr($value, strlen($base)), '?#'));
        $unsafe = $key === ''
            || preg_match('#(^|/)\.{1,2}(/|$)#', $key) === 1
            || preg_match('/[\s"\'<>\\\\]/', $key) === 1;

        return $unsafe ? null : $key;
    }
}
