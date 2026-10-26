<?php

declare(strict_types=1);

namespace Watch\Application\CommandHandlers;

use InvalidArgumentException;
use Watch\Application\Commands\UpdateWatchCommand;
use Watch\Application\Services\WatchQuotaPolicy;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchSourceKind;
use Watch\Domain\ValueObjects\WatchStatus;
use Watch\Infrastructure\Security\WatchUrlGuard;

final class UpdateWatchCommandHandler
{
    public function __construct(
        private WatchRepositoryInterface $watches,
        private WatchSourceRepositoryInterface $sources,
        private WatchUrlGuard $urls,
        private WatchQuotaPolicy $quotas,
    ) {
    }

    public function handle(UpdateWatchCommand $command): WatchEntity
    {
        $watch = $command->watch;
        $activating = $command->options->status === WatchStatus::ACTIVE->value
            && $watch->getStatus() !== WatchStatus::ACTIVE;
        if ($activating) {
            return $this->quotas->withinActiveWatchSlot(
                $watch->getWorkspace(),
                fn(): WatchEntity => $this->apply($command),
            );
        }
        return $this->apply($command);
    }

    private function apply(UpdateWatchCommand $command): WatchEntity
    {
        $watch = $command->watch;
        $options = $command->options;
        $config = $options->config;
        if ($config !== null) {
            $config['primary_urls'] = $this->syncPrimaryUrls(
                $watch,
                $config['primary_urls'] ?? $watch->getConfig()['primary_urls'] ?? [],
            );
        }
        $watch->reconfigure(
            $options->name,
            $options->mode,
            $options->topic,
            $options->frequencyMinutes,
            $options->timezone,
            $config,
            $options->objective,
        );
        if ($options->minConfidence !== null || $options->minNovelty !== null) {
            $watch->configureThresholds(
                $options->minConfidence ?? $watch->getMinConfidence(),
                $options->minNovelty ?? $watch->getMinNovelty(),
            );
        }
        if ($options->notifyUrgent !== null || $options->digestEnabled !== null || $options->digestTime !== null) {
            $watch->configureNotifications(
                $options->notifyUrgent ?? $watch->shouldNotifyUrgent(),
                $options->digestEnabled ?? $watch->isDigestEnabled(),
                $options->digestTime ?? $watch->getDigestTime(),
            );
        }
        if ($options->alertRecipients !== null) {
            $watch->setAlertRecipients($options->alertRecipients);
        }
        if ($options->everyChange !== null) {
            $watch->reportEveryChange($options->everyChange);
        }
        match ($options->status) {
            null => null,
            'active' => $watch->activate(),
            'paused' => $watch->pause(),
            'archived' => $watch->archive(),
            default => throw new InvalidArgumentException('Unknown watch status.'),
        };
        $this->watches->flush();
        return $watch;
    }

    /** @return list<string> */
    private function syncPrimaryUrls(WatchEntity $watch, mixed $requested): array
    {
        if (!is_array($requested)) {
            throw new InvalidArgumentException('Les sources officielles doivent être une liste d’URL surveillées.');
        }
        $urlSources = [];
        foreach ($this->sources->filterByWatch($watch) as $source) {
            if ($source->getKind() === WatchSourceKind::URL) {
                $urlSources[$source->getValue()] = $source;
            }
        }
        $primaryUrls = [];
        foreach (array_values(array_unique(array_map('strval', $requested))) as $url) {
            $validated = $this->urls->validate($url)->url;
            if (!isset($urlSources[$validated])) {
                throw new InvalidArgumentException(
                    'Chaque source officielle doit aussi figurer parmi les URL surveillées.'
                );
            }
            $primaryUrls[$validated] = true;
        }
        foreach ($urlSources as $url => $source) {
            $source->configurePrimary(isset($primaryUrls[$url]));
        }
        return array_keys($primaryUrls);
    }
}
