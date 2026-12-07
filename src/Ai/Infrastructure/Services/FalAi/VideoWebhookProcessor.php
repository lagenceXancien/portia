<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Kie\KieRelay;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaInspector;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Shared\Infrastructure\FileSystem\CdnInterface;
use stdClass;

class VideoWebhookProcessor
{
    private const MAX_INLINE_VIDEO_BYTES = 16 * 1024 * 1024;

    public function __construct(
        private Client $client,
        private ProviderMediaFetcher $mediaFetcher,
        private CdnInterface $cdn,
        private CostCalculator $calc,
        private BillingService $billing,
    ) {
    }

    public function __invoke(
        VideoEntity $entity,
        stdClass $data
    ): void {
        // Commandée par un Agent : son travail la paie, dans son plafond ; l'espace
        // n'est ni débité ni libéré ici (22/09, phase 1).
        if ($entity->hasMeta('paid_by_mission') && $this->billing !== null) {
            $this->billing->paidElsewhere(fn () => $this->process($entity, $data));
            return;
        }

        $this->process($entity, $data);
    }

    private function process(
        VideoEntity $entity,
        stdClass $data
    ): void {
        $user = $entity->getUser();
        $ws = $entity->getWorkspace();

        $incomingState = strtoupper((string) ($data->status ?? ''));
        if (
            $entity->getMeta('generation_stopped')
            || $entity->getState() === State::FAILED
            || (
                $entity->getState()->isSuccess()
                && !in_array($incomingState, ['COMPLETED', 'OK'], true)
            )
        ) {
            return;
        }

        // Update status
        $state = $data->status ?? null;
        match ($state) {
            'IN_QUEUE' => $entity->setState(State::QUEUED),
            'IN_PROGRESS' => $entity->setState(State::PROCESSING),
            'COMPLETED' => $entity->markCompleted(),
            'OK' => $entity->markCompleted(),
            'ERROR' => $entity->setState(State::FAILED),
            'FAILED' => $entity->setState(State::FAILED),
            'CANCELLED' => $entity->setState(State::FAILED),
            default => null,
        };

        if ($entity->getState() == State::FAILED) {
            $detail = $data->payload->detail ?? null;
            $entity->addMeta(
                'failure_reason',
                $this->client->normalizeProviderError(
                    $detail ?? $data->error ?? null,
                    'Video generation failed at the provider.',
                ),
            );

            $errorType = $data->error_type ?? null;
            if (
                $errorType === null
                && is_array($detail)
                && isset($detail[0])
                && $detail[0] instanceof stdClass
            ) {
                $errorType = $detail[0]->type ?? null;
            }
            if (is_string($errorType) && trim($errorType) !== '') {
                $entity->addMeta('provider_error_type', trim($errorType));
            }

            $reserved = new CreditCount(
                (float) ($entity->getMeta('reserved_credit') ?: 0)
            );

            $this->billing->release($ws, $reserved, $entity->getModel());
            return;
        }

        if (
            $entity->getState()->isSuccess()
            && !$entity->getOutputFile()
        ) {
            if (!isset($data->payload->video->url)) {
                $entity->setState(State::FAILED);
                $entity->addMeta('failure_reason', 'Provider completed without video output.');

                $reserved = new CreditCount(
                    (float) ($entity->getMeta('reserved_credit') ?: 0)
                );
                $ws->unallocate($reserved);

                return;
            }

            $url = $data->payload->video->url;
            $type = $data->payload->video->content_type ?? 'video/mp4';

            if (str_starts_with($url, 'data:')) {
                [$content, $type] = $this->decodeInlineVideo($url);
            } elseif (filter_var($url, FILTER_VALIDATE_URL)) {
                $resp = $entity->hasMeta(KieRelay::TASK)
                    ? $this->mediaFetcher->fetchKieVideo($url)
                    : $this->mediaFetcher->fetchFalVideo($url);
                $content = $resp->body;
                $type = $resp->contentType;
            } else {
                throw new ApiException(
                    'Provider returned an invalid video output.'
                );
            }

            $ext = $this->extensionForContentType($type);
            $key = $this->cdn->generatePath($ext, $ws, $user);
            $this->cdn->write($key, $content);

            $file = new FileEntity(
                new Storage($this->cdn->getAdapterLookupKey()),
                new ObjectKey($key),
                new Url($this->cdn->getUrl($key)),
                new Size(strlen($content)),
            );

            $entity->setOutputFile($file);
        }

        if (
            $entity->getState()->isSuccess()
            && ($entity->hasMeta('falai_response_url') || $entity->hasMeta(KieRelay::TASK))
            && !$entity->hasMeta('falai_cost_calculated')
        ) {
            $count = $this->billableUnits($data);

            if ($count === null && $entity->hasMeta(KieRelay::TASK)) {
                $count = 0.0; // kie.ai bills no units: the reserved estimate is the price.
            }
            if ($count === null) {
                $url = $entity->getMeta('falai_response_url');
                $resp = $this->client->sendQueueRequest('GET', $url);
                $header = trim(
                    $resp->getHeaderLine('x-fal-billable-units')
                );
                $count = is_numeric($header) ? (float) $header : 0.0;
            }

            if ($count > 0) {
                // fal's units already carry the references past those a model includes (23/11:
                // H3 Max, 5 s at 480P with 1,024 tokens over, came back as 5.4096 units).
                $cost = $this->calc->calculate(
                    $count,
                    $entity->getModel(),
                    params: (array) $entity->getRequestParams()
                );
            } else {
                $cost = new CreditCount(
                    (float) ($entity->getMeta('reserved_credit') ?: 0)
                );
            }

            $entity->addCost($cost);
            $entity->addMeta('falai_cost_calculated', true);
            $entity->addMeta('falai_billable_units', $count);

            $reserved = new CreditCount(
                (float) ($entity->getMeta('reserved_credit') ?: 0)
            );
            $this->billing->release($ws, $reserved, $entity->getModel());
            $this->billing->consume($ws, $cost, $entity->getModel());
        }
    }

    private function billableUnits(stdClass $data): ?float
    {
        $value = $data->billable_units ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    private function extensionForContentType(string $type): string
    {
        return match (strtolower(trim(explode(';', $type)[0]))) {
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            'video/x-m4v' => 'm4v',
            default => 'mp4',
        };
    }

    /** @return array{string,string} Decoded bytes and normalized MIME type. */
    private function decodeInlineVideo(string $url): array
    {
        if (strlen($url) > (int) ceil(self::MAX_INLINE_VIDEO_BYTES * 4 / 3) + 128) {
            throw new ApiException('Provider returned an oversized inline video.');
        }

        if (!preg_match('/^data:([^;,]+);base64,(.*)$/is', $url, $matches)) {
            throw new ApiException(
                'Provider returned an invalid inline video.'
            );
        }

        $type = strtolower(trim($matches[1]));
        if (
            !in_array($type, [
            'video/mp4',
            'video/quicktime',
            'video/webm',
            'video/x-m4v',
            ], true)
        ) {
            throw new ApiException(
                'Provider returned an unsupported inline video type.'
            );
        }

        $encoded = $matches[2];
        if (strlen($encoded) > (int) ceil(self::MAX_INLINE_VIDEO_BYTES * 4 / 3) + 4) {
            throw new ApiException(
                'Provider returned an oversized inline video.'
            );
        }

        $content = base64_decode($encoded, true);
        if (!is_string($content) || strlen($content) > self::MAX_INLINE_VIDEO_BYTES) {
            throw new ApiException(
                'Provider returned an invalid inline video encoding.'
            );
        }


        $media = ProviderMediaInspector::inspectVideo($content, $type);

        return [$content, $media->contentType];
    }
}
