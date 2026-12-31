<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderImageUpload;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaInspector;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderStorageReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderUploadReader;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Override;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ImageGeneratorService implements ImageServiceInterface
{
    private ?array $models = null;

    public function __construct(
        private Client $client,
        private Helper $helper,
        private CostCalculator $calc,
        private CdnInterface $cdn,
        private ModelRegistry $registry,
        private EntityManagerInterface $em,
        #[Inject('option.features.is_safety_enabled')]
        private bool $checkSafety = true,
        #[Inject('option.features.imagine.is_enabled')]
        private bool $isToolEnabled = false,
        #[Inject('option.falai.api_key')]
        private ?string $apiKey = null,
        private ?BillingService $billing = null,
        private ?RemovalTargetPhraser $phraser = null,
        #[Inject('option.features.tools.generate_media.is_enabled')]
        private ?bool $isChatGenerationEnabled = false,
    ) {
    }

    /**
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength) one request from its reservation to its hand back, read in order
     */
    #[Override]
    public function generateImage(
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
        ?array $params = null
    ): ImageEntity {
        $this->parseDirectory();
        $card = $this->models[$model->value] ?? null;
        $requiresPrompt = ($card['config']['prompt'] ?? true) !== false;

        if ($requiresPrompt && (!$params || !array_key_exists('prompt', $params))) {
            throw new DomainException('A prompt is required.');
        }

        if ($this->apiKey === null || trim($this->apiKey) === '') {
            throw new ApiException(
                'Fal API key is not configured. Please contact your workspace owner.'
            );
        }

        $params ??= [];
        foreach ($card['config']['params'] ?? [] as $field) {
            if (in_array($field['key'], ['num_images', 'num_results', 'num_samples'], true)) {
                $params[$field['key']] = $this->normalizeParamValue(
                    $params[$field['key']] ?? $field['default'] ?? 1,
                    $field,
                );
            }
        }

        $estimate = $this->calc->estimate($model, params: $params);
        if ($this->billing !== null) {
            $this->billing->reserve($workspace, $estimate, $model);
        } else {
            if (!$workspace->hasSufficientCredit($estimate)) {
                throw new InsufficientCreditsException();
            }
            $workspace->allocate($estimate);
        }
        $this->em->flush(); // Save the workspace with the allocated credits

        // Until fal accepts the job, any failure (a refused file, an upload
        // that breaks, the submit itself) hands the reservation back here:
        // the entity is not stored yet, so no later sweep would find it.
        try {
            $storedParams = $params;
            $this->stripSourceImageParams($storedParams);

            $entity = new ImageEntity(
                $workspace,
                $user,
                $model,
                RequestParams::fromArray($storedParams),
            );

            [$endpoint, $data] = $this->buildRequestPayload(
                $card,
                $model,
                $params,
                $workspace,
                $user
            );

            $query = [];
            $callbackUrl = $this->helper->getCallBackUrl($entity);
            if ($callbackUrl !== null) {
                $query['fal_webhook'] = $callbackUrl;
            }

            $resp = $this->client->sendRequest(
                'POST',
                $endpoint,
                $data,
                $query
            );
        } catch (Throwable $th) {
            $this->releaseReservation($workspace, $estimate, $model);
            throw $th;
        }

        $content = json_decode(ProviderResponseReader::read($resp));

        $this->client->queuePath((string) ($content->response_url ?? ''));
        // Only what was really reserved (#703): a workspace on its own provider
        // key, or an Agent's take paid by its mission, reserved nothing here.
        $billable = $this->billing === null || $this->billing->isBillable($workspace, $model);
        $entity->addMeta('reserved_credit', $billable ? $estimate->value : 0);
        $entity->addMeta('falai_id', $content->request_id);
        $entity->addMeta('falai_response_url', $content->response_url);

        if (isset($content->status_url)) {
            $this->client->queuePath((string) $content->status_url);
            $entity->addMeta('falai_status_url', $content->status_url);
        }

        if (isset($content->cancel_url)) {
            $this->client->queuePath((string) $content->cancel_url);
            $entity->addMeta('falai_cancel_url', $content->cancel_url);
        }

        $entity->setState(State::QUEUED);

        return $entity;
    }

    /**
     * The reverse of the reservation above, written at once: an error
     * response discards every change left unflushed.
     */
    private function releaseReservation(
        WorkspaceEntity $workspace,
        CreditCount $estimate,
        Model $model,
    ): void {
        if ($this->billing === null) {
            $workspace->unallocate($estimate);
        }
        $this->billing?->release($workspace, $estimate, $model);
        $this->em->flush();
    }

    /**
     * @return array{0:string,1:array<string,mixed>}
     */
    private function buildRequestPayload(
        array $card,
        Model $model,
        array $params,
        ?WorkspaceEntity $workspace = null,
        ?UserEntity $user = null
    ): array {
        $endpoint = ($card['config']['endpoint'] ?? $model->value);
        $requiresPrompt = ($card['config']['prompt'] ?? true) !== false;
        $data = [];

        if ($requiresPrompt) {
            $data[$card['config']['prompt_field'] ?? 'prompt'] = $params['prompt'];
            // Queue polling needs a durable provider URL. Fal returns an
            // inline data URI and omits the result from request history when
            // sync_mode is enabled, which makes later polling unreliable and
            // can produce very large JSON responses.
            $data['sync_mode'] = false;

            if (($card['config']['default_num_images'] ?? true) !== false) {
                $data['num_images'] = 1;
            }

            // Fal attend safety_tolerance en chaîne ("1" à "6").
            if ($model->value === 'fal-ai/flux-pro') {
                $data['safety_tolerance'] = $this->checkSafety ? '2' : '6';
            } elseif (in_array($model->value, ['fal-ai/flux/schnell', 'fal-ai/flux/dev'], true)) {
                $data['enable_safety_checker'] = $this->checkSafety;
            }

            if (
                isset($params['negative_prompt'])
                && ($card['config']['negative_prompt'] ?? false)
            ) {
                $data['negative_prompt'] = $params['negative_prompt'];
            }
        }

        foreach ($card['config']['params'] ?? [] as $p) {
            if (!array_key_exists($p['key'], $params)) {
                continue;
            }

            $val = $this->normalizeParamValue($params[$p['key']], $p);
            if ($val === null) {
                continue;
            }

            $field = $p['field'] ?? $p['key'];
            $data[$field] = $val;
        }

        foreach ($card['config']['json_params'] ?? [] as $p) {
            if (!array_key_exists($p['key'], $params)) {
                continue;
            }

            $val = $this->normalizeJsonParamValue($params[$p['key']]);
            if ($val !== null) {
                $field = $p['field'] ?? $p['key'];
                $data[$field] = $val;
            }
        }

        $sourceImageUrl = $this->resolveSourceImageUrl($params);
        $sourceImageTarget = trim((string) ($params['source_image_target'] ?? 'images')) ?: 'images';

        $hasLegacyImages = false;
        if (
            isset($card['config']['images'])
            && ($sourceImageTarget === 'images' || isset($params['images']))
        ) {
            $limit = $card['config']['images']['limit'] ?? 1;
            $urls = [];

            if ($sourceImageUrl && $sourceImageTarget === 'images') {
                $urls[] = $sourceImageUrl;
            }

            if (isset($params['images'])) {
                $urls = array_merge(
                    $urls,
                    $this->uploadFiles(
                        $params['images'],
                        max(0, $limit - count($urls)),
                        $workspace,
                        $user
                    )
                );
            }

            $urls = array_slice(array_values(array_unique($urls)), 0, $limit);

            if ($urls) {
                $hasLegacyImages = true;
                $this->assignMediaUrls($data, $urls, $card['config']['images']);
            }
        }

        foreach ($card['config']['media_inputs'] ?? [] as $input) {
            $urls = $this->resolveMediaInputUrls(
                $params,
                $input,
                $workspace,
                $user,
                $sourceImageUrl,
                $sourceImageTarget
            );
            if (!$urls) {
                continue;
            }

            $this->assignMediaUrls($data, $urls, $input);

            if (isset($input['endpoint'])) {
                $endpoint = $input['endpoint'];
            }
        }

        if (
            $hasLegacyImages
            && isset($card['config']['images']['endpoint'])
        ) {
            $endpoint = $card['config']['images']['endpoint'];
        }

        if (isset($data['size'])) {
            $data['image_size'] = $data['size'];
            unset($data['size']);
        }

        // Sans masque, la suppression d'objet segmente à partir d'un nom
        // d'objet anglais : la consigne de l'utilisateur est traduite en nom.
        if ($endpoint === '/fal-ai/object-removal' && $this->phraser && !empty($data['prompt'])) {
            $data['prompt'] = $this->phraser->phrase((string) $data['prompt'], $workspace);
        }

        // Sécurité activée par l'admin : un réglage avancé de l'utilisateur
        // ne peut pas relâcher le contrôle du fournisseur.
        if ($this->checkSafety) {
            if (array_key_exists('enable_safety_checker', $data)) {
                $data['enable_safety_checker'] = true;
            }

            if ((int) ($data['safety_tolerance'] ?? 0) > 2) {
                $data['safety_tolerance'] = '2';
            }
        }

        return [$endpoint, $data];
    }

    private function normalizeParamValue(mixed $value, array $config): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (in_array($config['key'] ?? '', ['num_images', 'num_results', 'num_samples'], true)) {
            $count = filter_var($value, FILTER_VALIDATE_INT);
            if ($count === false || $count < ($config['min'] ?? 1) || $count > ($config['max'] ?? 10)) {
                throw new DomainException('The number of images requested exceeds the model’s limits.');
            }
            return $count;
        }

        $allowed = array_map(fn($o) => $o['value'], $config['options'] ?? []);
        if ($allowed && !in_array($value, $allowed, false)) {
            return null;
        }

        return $this->castParamValue($value, $config['type'] ?? 'string');
    }

    private function castParamValue(mixed $value, string $type): mixed
    {
        if ($value === 'true' || $value === true) {
            return true;
        }

        if ($value === 'false' || $value === false) {
            return false;
        }

        return match ($type) {
            'integer' => (int) $value,
            'number', 'float' => (float) $value,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'json', 'array', 'object', 'list' => $this->normalizeJsonParamValue($value),
            default => $value,
        };
    }

    private function normalizeJsonParamValue(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * @return string[]
     */
    private function resolveMediaInputUrls(
        array $params,
        array $input,
        ?WorkspaceEntity $workspace,
        ?UserEntity $user,
        ?string $sourceImageUrl = null,
        ?string $sourceImageTarget = null
    ): array {
        $key = $input['key'] ?? $input['field'] ?? null;
        if (!$key) {
            return [];
        }

        $limit = $input['limit'] ?? 1;
        $fileKey = 'media_' . $key;
        $urls = [];
        $sourceImageTarget = trim((string) ($sourceImageTarget ?? '')) ?: 'images';

        if (
            $sourceImageUrl
            && in_array($sourceImageTarget, [$key, 'media:' . $key], true)
        ) {
            $urls[] = $sourceImageUrl;
        }

        if (isset($params[$fileKey])) {
            $urls = array_merge(
                $urls,
                $this->uploadFiles(
                    $params[$fileKey],
                    max(0, $limit - count($urls)),
                    $workspace,
                    $user
                )
            );
        }

        // No `$params[$key]` branch: a URL a client puts on the input key was never checked against
        // a workspace. Inputs are uploads (`media_<key>`) or the server-resolved source above (R-A1).

        return array_slice(array_values(array_unique($urls)), 0, $limit);
    }

    /**
     * @return string[]
     */
    private function uploadFiles(
        mixed $files,
        int $limit,
        ?WorkspaceEntity $workspace,
        ?UserEntity $user
    ): array {
        if ($limit <= 0) {
            return [];
        }

        if (!$workspace || !$user) {
            return [];
        }

        if (!is_array($files)) {
            $files = [$files];
        }

        $urls = [];

        foreach ($files as $file) {
            if (!$file instanceof UploadedFileInterface) {
                continue;
            }

            $clientType = strtolower(trim(strtok(
                (string) $file->getClientMediaType(),
                ';',
            ) ?: ''));
            if (str_starts_with($clientType, 'image/')) {
                $validated = ProviderImageUpload::fromUploadedFile($file);
                $contents = $validated->contents;
                $filename = $validated->filename;
                $contentType = $validated->contentType;
            } elseif (str_starts_with($clientType, 'audio/')) {
                $contents = ProviderUploadReader::read($file, 50 * 1024 * 1024);
                $media = ProviderMediaInspector::inspectAudio(
                    $contents,
                    $clientType,
                );
                $filename = 'provider-media.' . $media->extension;
                $contentType = $media->contentType;
            } elseif (str_starts_with($clientType, 'video/')) {
                $contents = ProviderUploadReader::read($file, 128 * 1024 * 1024);
                $media = ProviderMediaInspector::inspectVideo(
                    $contents,
                    $clientType,
                );
                $filename = 'provider-media.' . $media->extension;
                $contentType = $media->contentType;
            } else {
                throw new DomainException('This file type isn’t supported.');
            }

            $urls[] = $this->client->uploadFileToCdn(
                $contents,
                $filename,
                $contentType,
            );

            if (count($urls) >= $limit) {
                break;
            }
        }

        return $urls;
    }

    private function resolveSourceImageUrl(array $params): ?string
    {
        $objectKey = trim((string) ($params['source_image_object_key'] ?? ''));
        if ($objectKey !== '') {
            $contents = ProviderStorageReader::read(
                $this->cdn,
                $objectKey,
                25 * 1024 * 1024,
            );
            if ($contents !== '') {
                $media = ProviderMediaInspector::inspectImage(
                    $contents,
                    trim((string) ($params['source_image_content_type'] ?? 'image/png'))
                        ?: 'image/png',
                );
                return $this->client->uploadFileToCdn(
                    $contents,
                    'provider-source-image.' . $media->extension,
                    $media->contentType,
                );
            }
        }

        return $this->normalizeUrlList($params['source_image_url'] ?? null)[0] ?? null;
    }

    private function stripSourceImageParams(array &$params): void
    {
        foreach (array_keys($params) as $key) {
            $key = (string) $key;
            if (
                str_starts_with($key, 'source_image_')
                || str_starts_with($key, 'media_')
                || $key === 'images'
                || str_ends_with($key, '_url')
                || str_ends_with($key, '_urls')
            ) {
                unset($params[$key]);
            }
        }
    }

    /**
     * @return string[]
     */
    private function normalizeUrlList(mixed $value): array
    {
        if (!is_array($value)) {
            $value = $value ? [$value] : [];
        }

        return array_values(array_filter(array_map(function ($url) {
            $url = trim((string) $url);

            if (str_starts_with($url, 'data:')) {
                return $url;
            }

            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

            return in_array($scheme, ['http', 'https'], true)
                && filter_var($url, FILTER_VALIDATE_URL) !== false
                && $this->isProviderAccessibleUrl($url)
                    ? $url
                    : null;
        }, $value)));
    }

    private function isProviderAccessibleUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1', 'lvh.me'], true)) {
            return false;
        }

        return !str_ends_with($host, '.localhost')
            && !str_ends_with($host, '.lvh.me');
    }

    private function assignMediaUrls(array &$data, array $urls, array $config): void
    {
        if (!$urls) {
            return;
        }

        $field = $config['field'] ?? null;
        $limit = $config['limit'] ?? 1;
        $structure = $config['structure'] ?? 'urls';

        if (!$field) {
            $field = $limit > 1 ? 'image_urls' : 'image_url';
        }

        if ($structure === 'objects') {
            $urlKey = $config['url_key'] ?? 'image_url';
            $defaults = $config['defaults'] ?? [];

            $data[$field] = array_map(
                fn(string $url) => array_merge([$urlKey => $url], $defaults),
                $urls
            );
            return;
        }

        if (($config['multiple'] ?? false) || $limit > 1) {
            $data[$field] = $urls;
            return;
        }

        $data[$field] = $urls[0];
    }

    #[Override]
    public function supportsModel(Model $model): bool
    {
        $this->parseDirectory();
        return array_key_exists($model->value, $this->models);
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        $this->parseDirectory();

        foreach ($this->models as $key => $model) {
            yield new Model($key);
        }
    }

    private function parseDirectory(): void
    {
        if ($this->models !== null) {
            return;
        }

        // Two doors to the same models. Hiding the standalone Imagine
        // app used to empty this list, which silently took image
        // generation out of chat too -- and only for the providers
        // that read the flag, so OpenAi and xAi kept working and the
        // behaviour looked arbitrary. Either surface being on is
        // reason enough to load them.
        if (!$this->isToolEnabled && !$this->isChatGenerationEnabled) {
            $this->models = [];
            return;
        }

        $services = array_filter($this->registry['directory'], fn($service) => $service['key'] === 'falai');

        if (count($services) === 0) {
            $this->models = [];
            return;
        }

        $service = array_values($services)[0];
        $models = array_filter($service['models'], fn($model) => $model['type'] === 'image');

        $this->models = array_reduce($models, function ($carry, $model) {
            $carry[$model['key']] = $model;
            return $carry;
        }, []);
    }
}
