<?php

declare(strict_types=1);

namespace Watch\Application\Migration;

use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Watch\Application\CommandHandlers\CreateWatchCommandHandler;
use Watch\Application\Commands\CreateWatchCommand;
use Watch\Application\Commands\CreateWatchOptions;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchSourceEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchMode;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final readonly class LegacyWebMonitorFacade
{
    public function __construct(
        private WatchRepositoryInterface $watches,
        private WatchSourceRepositoryInterface $sources,
        private CreateWatchCommandHandler $create,
    ) {
    }

    public function create(
        WorkFolderEntity $folder,
        UserEntity $owner,
        string $url,
        ?string $title,
        int $frequency,
    ): WatchEntity {
        $name = trim((string) $title);
        if ($name === '') {
            $name = (string) (parse_url($url, PHP_URL_HOST) ?: $url);
        }
        return $this->create->handle(new CreateWatchCommand(
            $folder,
            $owner,
            $name,
            WatchMode::URL,
            null,
            [$url],
            new CreateWatchOptions([
                'frequency_minutes' => $frequency,
                'timezone' => 'UTC',
                'config' => ['compatibility' => ['created_via' => 'web_monitor_api']],
            ]),
        ));
    }

    /** @return iterable<WatchEntity> */
    public function forFolder(WorkFolderEntity $folder): iterable
    {
        foreach ($this->watches->filterByFolder($folder) as $watch) {
            if ($watch instanceof WatchEntity) {
                yield $watch;
            }
        }
    }

    public function find(Id $monitorId): ?WatchEntity
    {
        return $this->watches->findByLegacyWebMonitorId($monitorId) ?? $this->watches->find($monitorId);
    }

    public function update(WatchEntity $watch, ?int $frequency, ?string $status): WatchEntity
    {
        if ($frequency !== null) {
            $watch->reconfigure(frequencyMinutes: $frequency);
        }
        match ($status) {
            null => null,
            'active' => $watch->activate(),
            'paused' => $watch->pause(),
            default => throw new InvalidArgumentException('Invalid monitor status.'),
        };
        $this->watches->flush();
        return $watch;
    }

    /** @return array<string,mixed> */
    public function payload(WatchEntity $watch): array
    {
        $url = null;
        foreach ($this->sources->filterByWatch($watch) as $source) {
            if ($source instanceof WatchSourceEntity && $source->getKind()->value === 'url') {
                $url = $source->getValue();
                break;
            }
        }
        $legacyId = $watch->getLegacyWebMonitorId();
        return [
            'id' => (string) ($legacyId ?? $watch->getId()),
            'watch_id' => (string) $watch->getId(),
            'url' => $url,
            'title' => $watch->getName(),
            'frequency_minutes' => $watch->getFrequencyMinutes(),
            'status' => $watch->getStatus()->value,
            'health' => $watch->getHealth()->value,
            'last_checked_at' => $watch->getLastRunAt()?->getTimestamp(),
            'next_check_at' => $watch->getNextRunAt()?->getTimestamp(),
            'metadata' => [
                'last_error' => $watch->getLastErrorMessage(),
                'legacy_web_monitor_id' => $legacyId === null ? null : (string) $legacyId,
                'deprecated' => true,
            ],
            'redirect_url' => '/app/routines?watch_id=' . $watch->getId(),
        ];
    }
}
