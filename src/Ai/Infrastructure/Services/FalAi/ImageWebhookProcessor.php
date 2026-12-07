<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Kie\KieRelay;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaInspector;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderSvgSanitizer;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use stdClass;

class ImageWebhookProcessor
{
    private const MAX_INLINE_IMAGE_BYTES = 25 * 1024 * 1024;

    public function __construct(
        private Client $client,
        private ProviderMediaFetcher $mediaFetcher,
        private CdnInterface $cdn,
        private CostCalculator $calc,
        private EventDispatcherInterface $dispatcher,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?BillingService $billing = null,
    ) {
    }

    public function __invoke(
        ImageEntity $entity,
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
        ImageEntity $entity,
        stdClass $data
    ): void {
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
                    'Image generation failed at the provider.',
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
            if ($this->billing !== null) {
                $this->billing->release($ws, $reserved, $entity->getModel());
            } else {
                $ws->unallocate($reserved);
            }

            return;
        }

        if (
            $entity->getState()->isSuccess()
            && !$entity->getOutputFile()
        ) {
            $images = $this->extractImageOutputs($data->payload ?? null);
            if (!$images) {
                $entity->setState(State::FAILED);
                $entity->addMeta('failure_reason', 'Provider completed without image output.');
                $reserved = new CreditCount((float) ($entity->getMeta('reserved_credit') ?: 0));
                if ($this->billing !== null) {
                    $this->billing->release($ws, $reserved, $entity->getModel());
                } else {
                    $ws->unallocate($reserved);
                }
                return;
            }

            $files = [];
            try {
                foreach ($images as $index => $image) {
                    $file = $this->storeImageOutput($entity, $image);
                    $file->addMeta('output_index', $index);
                    $files[] = $file;
                }
            } catch (\Throwable $error) {
                foreach ($files as $file) {
                    try {
                        $this->cdn->delete($file->getObjectKey()->value);
                    } catch (\Throwable) {
                        // Preserve the original provider/storage error.
                    }
                }
                throw $error;
            }

            $entity->setOutputFile($files[0]);
            foreach (array_slice($files, 1) as $file) {
                $entity->addOutputFile($file);
            }
        }

        if (
            $entity->getState()->isSuccess()
            && ($entity->hasMeta('falai_response_url') || $entity->hasMeta(KieRelay::TASK))
            && !$entity->hasMeta('falai_cost_calculated')
        ) {
            $count = $this->billableUnits($data);

            // Polling already fetched the result response. Reuse its billing
            // header so a redundant provider request cannot roll back a
            // successfully downloaded image. Webhooks still use the fallback.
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
            // fal counts in its own unit -- an image, a megapixel, a cent
            // (Ideogram, 0.75 for a Turbo image), a dollar (GPT Image) or a
            // tenth of a cent (Krea) -- and a rate per image multiplied by it
            // billed Ideogram's Quality as two images and would bill a Krea
            // image sixty times (01/10). Its units are kept only where the
            // rate counts the same thing (megapixels); otherwise, and when a
            // queue endpoint omits the header, the images made are the
            // consumption evidence, priced by the tier asked.
            $unit = $this->calc->unitOf($entity->getModel());
            if ($count <= 0 || $unit === null || in_array($unit, ['image', 'images', 'generation', 'generations'], true)) {
                $count = count($this->extractImageOutputs($data->payload ?? null));
            }

            $cost = $this->calc->calculate(
                $count,
                $entity->getModel(),
                params: (array) $entity->getRequestParams()
            );
            if ($entity->hasMeta(KieRelay::TASK)) {
                // kie.ai counts no units: the estimate reserved for the request is its price.
                $cost = new CreditCount((float) ($entity->getMeta('reserved_credit') ?: 0));
            }

            $entity->addCost($cost);
            $entity->addMeta('falai_cost_calculated', true);
            $entity->addMeta('falai_billable_units', $count);

            $reserved = new CreditCount(
                (float) ($entity->getMeta('reserved_credit') ?: 0)
            );
            if ($this->billing !== null) {
                $this->billing->release($ws, $reserved, $entity->getModel());
                $this->billing->consume($ws, $cost, $entity->getModel());
            } else {
                $ws->unallocate($reserved);
                $ws->deductCredit($cost, $this->negativeBalance);
                $this->dispatcher->dispatch(new CreditUsageEvent($ws, $cost));
            }
        }
    }

    private function billableUnits(stdClass $data): ?float
    {
        $value = $data->billable_units ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /** @return list<stdClass> */
    private function extractImageOutputs(mixed $payload): array
    {
        $images = $payload->images ?? (isset($payload->image) ? [$payload->image] : []);
        if (!is_array($images)) {
            throw new ApiException('Provider returned an invalid image output list.');
        }
        foreach ($images as $image) {
            if (!$image instanceof stdClass || !is_string($image->url ?? null) || $image->url === '') {
                throw new ApiException('Provider returned an invalid image output.');
            }
        }
        return array_values($images);
    }

    private function storeImageOutput(ImageEntity $entity, stdClass $image): ImageFileEntity
    {
        $ws = $entity->getWorkspace();
        $user = $entity->getUser();
        $type = isset($image->content_type) ? $image->content_type : 'image/png';
        $url = $image->url;

        if (str_starts_with($url, 'data:')) {
            [$content, $type] = $this->decodeInlineImage($url);
        } elseif (filter_var($url, FILTER_VALIDATE_URL)) {
            $resp = $entity->hasMeta(KieRelay::TASK)
                ? $this->mediaFetcher->fetchKieImage($url)
                : $this->mediaFetcher->fetchFalImage($url);
            $content = $resp->body;
            $type = $resp->contentType;
        } else {
            throw new ApiException(
                'Provider returned an invalid image output.'
            );
        }

        $type = strtolower(trim(explode(';', $type)[0]));
        if ($type === 'image/svg+xml') {
            $svg = ProviderSvgSanitizer::sanitize($content);
            $content = $svg->contents;
            $width = $svg->width;
            $height = $svg->height;
            $blurHash = new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj');
        } else {
            $img = imagecreatefromstring($content);

            if (!$img) {
                throw new ApiException('Provider returned an unsupported image output.');
            }

            $width = imagesx($img);
            $height = imagesy($img);
            $blurHash = BlurhashGenerator::generateBlurHash($img, $width, $height);
            imagedestroy($img);
        }

        // Only validated media reaches public storage.
        $name = $this->cdn->generatePath($this->extensionForContentType($type), $ws, $user);
        $this->cdn->write($name, $content);

        $file = new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($content)),
            new Width($width),
            new Height($height),
            $blurHash,
        );

        return $file;
    }

    private function extensionForContentType(string $type): string
    {
        $type = strtolower(trim(explode(';', $type)[0]));

        return match ($type) {
            'image/avif' => 'avif',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
            'image/webp' => 'webp',
            'image/jpeg', 'image/jpg' => 'jpg',
            default => 'png',
        };
    }

    /** @return array{string,string} Decoded bytes and normalized MIME type. */
    private function decodeInlineImage(string $url): array
    {
        if (strlen($url) > (int) ceil(self::MAX_INLINE_IMAGE_BYTES * 4 / 3) + 128) {
            throw new ApiException('Provider returned an oversized inline image.');
        }

        if (!preg_match('/^data:([^;,]+);base64,(.*)$/is', $url, $matches)) {
            throw new ApiException(
                'Provider returned an invalid inline image.'
            );
        }

        $type = strtolower(trim($matches[1]));
        if (
            !in_array($type, [
            'image/gif',
            'image/jpeg',
            'image/png',
            'image/svg+xml',
            'image/webp',
            ], true)
        ) {
            throw new ApiException(
                'Provider returned an unsupported inline image type.'
            );
        }

        $encoded = $matches[2];
        if (strlen($encoded) > (int) ceil(self::MAX_INLINE_IMAGE_BYTES * 4 / 3) + 4) {
            throw new ApiException(
                'Provider returned an oversized inline image.'
            );
        }

        $content = base64_decode($encoded, true);
        if (!is_string($content) || strlen($content) > self::MAX_INLINE_IMAGE_BYTES) {
            throw new ApiException(
                'Provider returned an invalid inline image encoding.'
            );
        }

        if ($type === 'image/svg+xml') {
            $svg = ProviderSvgSanitizer::sanitize($content);

            return [$svg->contents, 'image/svg+xml'];
        }

        $media = ProviderMediaInspector::inspectImage($content, $type);

        return [
            $content,
            $media->contentType,
        ];
    }
}
