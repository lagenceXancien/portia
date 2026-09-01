<?php

declare(strict_types=1);

namespace Presentation\Response;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\Stream;

final class PrivateFileResponse extends Response
{
    private const INLINE_MIME_TYPES = [
        'image/webp',
        'audio/mpeg',
        'audio/ogg',
        'audio/webm',
        'audio/wav',
        'audio/x-wav',
        'audio/mp4',
    ];

    public function __construct(
        string $contents,
        string $filename,
        bool $allowInline = true,
    ) {
        $detectedType = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))
            ->buffer($contents));
        $inline = $allowInline
            && in_array($detectedType, self::INLINE_MIME_TYPES, true);
        $disposition = $inline ? 'inline' : 'attachment';
        $safeFilename = self::safeFilename($filename);

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($contents);
        $stream->rewind();

        parent::__construct($stream, StatusCode::OK, [
            'Content-Type' => $inline ? $detectedType : 'application/octet-stream',
            'Content-Disposition' => sprintf(
                '%s; filename="%s"; filename*=UTF-8\'\'%s',
                $disposition,
                $safeFilename,
                rawurlencode($filename),
            ),
            'Content-Length' => (string) strlen($contents),
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private static function safeFilename(string $filename): string
    {
        $filename = basename(str_replace(["\r", "\n", '"'], '', $filename));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $filename);
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $ascii ?: 'download');

        return trim((string) $ascii, '._') ?: 'download';
    }
}
