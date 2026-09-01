<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\State;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;

final class OpenAiWebhookDelivery
{
    public function __construct(
        private OpenAiWebhookVideoStore $videos,
        private VideoWebhookProcessor $processor,
        private OpenAiWebhookRejectionLogger $rejections,
    ) {
    }

    public function deliver(VerifiedOpenAiWebhook $webhook): void
    {
        $this->videos->withLockedVideo(
            $webhook->externalId,
            function (VideoEntity $video) use ($webhook): void {
                $this->apply($video, $webhook);
            },
        );
    }

    private function apply(
        VideoEntity $video,
        VerifiedOpenAiWebhook $webhook,
    ): void {
        $processed = $this->processedDigests($video);
        if (in_array($webhook->messageDigest, $processed, true)) {
            $this->rejections->digest($webhook->messageDigest, 'replay');
            return;
        }

        if ($this->isTerminal($video)) {
            $this->rememberDigest($video, $processed, $webhook->messageDigest);
            return;
        }

        $this->assertProcessable($video);
        ($this->processor)($video, $webhook->payload);
        $this->rememberDigest($video, $processed, $webhook->messageDigest);
    }

    /** @return list<string> */
    private function processedDigests(VideoEntity $video): array
    {
        $processed = $video->getMeta('openai_webhook_digests');
        if (!is_array($processed)) {
            return [];
        }

        return array_values(array_filter(
            $processed,
            static fn(mixed $digest): bool => is_string($digest),
        ));
    }

    private function isTerminal(VideoEntity $video): bool
    {
        return in_array(
            $video->getState(),
            [State::COMPLETED, State::FAILED],
            true,
        );
    }

    private function assertProcessable(VideoEntity $video): void
    {
        if (
            in_array(
                $video->getState(),
                [State::QUEUED, State::PROCESSING],
                true,
            )
        ) {
            return;
        }

        throw new HttpException('Invalid request', StatusCode::CONFLICT);
    }

    /** @param list<string> $processed */
    private function rememberDigest(
        VideoEntity $video,
        array $processed,
        string $digest,
    ): void {
        $processed[] = $digest;
        $video->addMeta(
            'openai_webhook_digests',
            array_slice(array_values(array_unique($processed)), -32),
        );
    }
}
