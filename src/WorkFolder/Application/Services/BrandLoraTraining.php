<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalClient;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Easy\Container\Attributes\Inject;
use File\Infrastructure\FileService;
use Psr\EventDispatcher\EventDispatcherInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderBrandKit;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A model trained on a client's product or character (LoRA, t13, 28/09): the photos
 * of its brand kit go to fal's FLUX.2 trainer, and the trained weights join the kit,
 * where the video Agent picks them up to keep the product identical in every image.
 * Paid once, up front, by the workspace; given back if the training fails.
 */
final class BrandLoraTraining
{
    public const TRAINER = 'fal-ai/flux-2-trainer';
    public const STEPS = 1000;
    private const MIN_IMAGES = 5;
    private const MAX_IMAGES = 40;
    private const TRAINABLE_ROLES = ['product', 'photo'];

    /** What a refused training says to the person, from the reason start() gave. */
    public static function explain(DomainException $refused): string
    {
        return match ($refused->getMessage()) {
            'lora_client_folder_only' => __('Only a client folder can train a model.'),
            'lora_name_or_trigger_invalid' => __('Give the model a name and a single trigger word (letters, digits, - or _).'),
            'lora_needs_5_to_40_photos' => __('Choose between 5 and 40 kit photos with the Product or Photo role.'),
            'lora_tariff_missing' => __('Training is not priced yet. Ask an administrator to set its rate.'),
            'lora_photo_unavailable', 'lora_photo_not_an_image' => __('One of the photos can no longer be read. Remove it and try again.'),
            default => __('The provider refused the training. No credits were used.'),
        };
    }

    public function __construct(
        private FalClient $fal,
        private EntityManagerInterface $em,
        private FileService $files,
        private CostCalculator $calculator,
        private EventDispatcherInterface $dispatcher,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        private ?\Billing\Domain\Services\WorkspaceCreditLedger $ledger = null,
        private ?SafeFileRemover $removal = null,
    ) {
    }

    private function removal(): SafeFileRemover
    {
        return $this->removal ??= new SafeFileRemover();
    }

    /** What a training costs, in credits; 0 when no tariff is set for the trainer. */
    public function estimate(int $steps = self::STEPS): float
    {
        return round((float) $this->calculator->calculate($steps, self::TRAINER)->value, 2);
    }

    /**
     * @param list<string> $fileIds library items of the kit, with the product or photo role
     * @return array<string,mixed> the new model as the kit keeps it
     */
    public function start(WorkspaceEntity $workspace, WorkFolderEntity $folder, string $name, string $trigger, array $fileIds): array
    {
        if ($folder->getType() !== WorkFolderType::CLIENT) { throw new DomainException('lora_client_folder_only'); }
        $name = trim($name);
        $trigger = trim($trigger);
        if ($name === '' || mb_strlen($name) > 80 || !preg_match('/^[\p{L}\p{N}_-]{2,40}$/u', $trigger)) { throw new DomainException('lora_name_or_trigger_invalid'); }
        $kit = $folder->getBrandKit();
        $trainable = [];
        foreach ($kit['files'] as $file) { if (in_array($file['role'], self::TRAINABLE_ROLES, true)) { $trainable[$file['id']] = true; } }
        $linked = [];
        foreach ($folder->getLinks() as $link) {
            if ($link->getType() === WorkFolderLinkType::LIBRARY_ITEM) { $linked[strtolower((string) $link->getResourceId())] = true; }
        }
        $ids = array_values(array_unique(array_map(fn ($id) => strtolower(trim((string) $id)), $fileIds)));
        $ids = array_values(array_filter($ids, fn ($id) => isset($trainable[$id], $linked[$id])));
        if (count($ids) < self::MIN_IMAGES || count($ids) > self::MAX_IMAGES) { throw new DomainException('lora_needs_5_to_40_photos'); }
        $cost = $this->estimate();
        if ($cost <= 0) { throw new DomainException('lora_tariff_missing'); }

        $zip = $this->archive($workspace, $ids);
        $url = $this->fal->uploadFileToCdn($zip, 'lora-' . $trigger . '.zip', 'application/zip');
        $response = $this->fal->sendRequest('POST', self::TRAINER, [
            'image_data_url' => $url, 'steps' => self::STEPS, 'default_caption' => $trigger . ' ' . $name,
        ]);
        $queued = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() >= 300 || !is_array($queued) || empty($queued['status_url']) || empty($queued['response_url'])) {
            throw new DomainException('lora_training_refused');
        }

        // Paid once the provider has taken the job, never before.
        // Sous le verrou de l'espace : deux débits simultanés ne s'écrasent plus (C2-31).
        $debit = fn () => $workspace->deductCredit(new CreditCount($cost), $this->negativeBalance);
        $this->ledger === null ? $debit() : $this->ledger->apply($workspace, $debit);
        $this->dispatcher->dispatch(new CreditUsageEvent($workspace, new CreditCount($cost)));
        $lora = ['id' => Uuid::uuid7()->toString(), 'name' => $name, 'trigger' => $trigger, 'status' => 'training', 'url' => '',
            'status_url' => (string) $queued['status_url'], 'response_url' => (string) $queued['response_url'], 'credits' => $cost, 'created_at' => time()];
        $kit['loras'][] = $lora;
        $folder->setBrandKit($kit);
        $this->em->flush();
        return $lora;
    }

    /** Asks fal where the trainings of this folder stand; true when one changed. */
    public function refresh(WorkspaceEntity $workspace, WorkFolderEntity $folder): bool
    {
        $kit = $folder->getBrandKit();
        $changed = false;
        foreach ($kit['loras'] as $i => $lora) {
            if ($lora['status'] !== 'training') { continue; }
            try {
                $status = json_decode((string) $this->fal->sendQueueRequest('GET', $lora['status_url'])->getBody(), true);
            } catch (\Throwable) { continue; }
            $state = strtoupper((string) ($status['status'] ?? ''));
            if (in_array($state, ['IN_QUEUE', 'IN_PROGRESS', ''], true)) { continue; }
            $result = $state === 'COMPLETED' ? $this->fal->readQueueResult($lora['response_url']) : null;
            $weights = (string) ($result?->payload?->diffusers_lora_file?->url ?? '');
            if ($state === 'COMPLETED' && $result === null) { continue; }
            if ($weights !== '' && str_starts_with($weights, 'https://')) {
                $kit['loras'][$i]['status'] = 'ready';
                $kit['loras'][$i]['url'] = $weights;
            } else {
                // Nothing trained: the workspace gets its credits back.
                $kit['loras'][$i]['status'] = 'failed';
                $workspace->addCredits(new CreditCount($lora['credits']));
            }
            $changed = true;
        }
        if ($changed) { $folder->setBrandKit($kit); $this->em->flush(); }
        return $changed;
    }

    /** The photos, numbered, in one zip for the trainer. */
    private function archive(WorkspaceEntity $workspace, array $ids): string
    {
        $path = $this->removal()->temporaryFile('lora');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        try {
            foreach ($ids as $n => $id) {
                $item = $this->em->find(AbstractLibraryItemEntity::class, $id);
                if (!$item instanceof AbstractLibraryItemEntity || (string) $item->getWorkspace()->getId() !== (string) $workspace->getId()) { throw new DomainException('lora_photo_unavailable'); }
                $file = method_exists($item, 'getOutputFile') && $item->getOutputFile() ? $item->getOutputFile() : (iterator_to_array($item->getFiles() ?? [])[0] ?? null);
                if ($file === null) { throw new DomainException('lora_photo_unavailable'); }
                $bytes = $this->files->getFileContents($file);
                $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
                $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
                if ($extension === null) { throw new DomainException('lora_photo_not_an_image'); }
                $zip->addFromString(sprintf('%02d.%s', $n + 1, $extension), $bytes);
            }
            $zip->close();
            return (string) file_get_contents($path);
        } finally {
            $this->removal()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }
}
