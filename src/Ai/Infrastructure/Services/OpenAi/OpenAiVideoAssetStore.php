<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\VideoEntity;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;

final class OpenAiVideoAssetStore
{
    private const MAX_VIDEO_BYTES = 128 * 1024 * 1024;
    private const MAX_IMAGE_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private Client $client,
        private CdnInterface $cdn,
        private OpenAiProviderTools $tools,
        private OpenAiStoredFileFactory $files,
        private OpenAiThumbnailDecoder $thumbnails,
    ) {
    }

    public function attach(VideoEntity $video, string $externalId): void
    {
        $writtenKeys = [];
        try {
            $writtenKeys[] = $this->attachVideo($video, $externalId);
            $writtenKeys[] = $this->attachThumbnail($video, $externalId);
        } catch (Throwable $error) {
            $this->cleanup($writtenKeys);
            throw $error;
        }
    }

    private function attachVideo(
        VideoEntity $video,
        string $externalId,
    ): string {
        $response = $this->client->sendRequest(
            'GET',
            '/v1/videos/' . rawurlencode($externalId) . '/content',
        );
        $contents = $this->tools->read($response, self::MAX_VIDEO_BYTES);
        $media = $this->tools->inspectVideo(
            $contents,
            $this->contentType($response->getHeaderLine('Content-Type')),
        );
        $key = $this->cdn->generatePath(
            $media->extension,
            $video->getWorkspace(),
            $video->getUser(),
        );

        $file = $this->files->video($key, strlen($contents));
        $this->cdn->write($key, $contents);
        $video->setOutputFile($file);

        return $key;
    }

    private function attachThumbnail(
        VideoEntity $video,
        string $externalId,
    ): string {
        $response = $this->client->sendRequest(
            'GET',
            '/v1/videos/' . rawurlencode($externalId) . '/content',
            params: ['variant' => 'thumbnail'],
        );
        $contents = $this->tools->read($response, self::MAX_IMAGE_BYTES);
        $media = $this->tools->inspectImage(
            $contents,
            $this->contentType($response->getHeaderLine('Content-Type')),
        );
        $metadata = $this->thumbnails->decode($contents);
        $key = $this->cdn->generatePath(
            $media->extension,
            $video->getWorkspace(),
            $video->getUser(),
        );
        $file = $this->files->image(
            $key,
            strlen($contents),
            $metadata->width,
            $metadata->height,
            $metadata->blurHash,
        );

        $this->cdn->write($key, $contents);
        $video->setCoverImage($file);

        return $key;
    }

    /** @param list<string> $writtenKeys */
    private function cleanup(array $writtenKeys): void
    {
        foreach (array_reverse($writtenKeys) as $key) {
            try {
                $this->cdn->delete($key);
            } catch (Throwable) {
                // Preserve the processing error; orphan cleanup can retry.
            }
        }
    }

    private function contentType(string $header): string
    {
        return strtolower(trim(strtok($header, ';') ?: ''));
    }
}
