<?php

declare(strict_types=1);

namespace Watch\Application\CommandHandlers;

use InvalidArgumentException;
use Watch\Application\Commands\CreateWatchCommand;
use Watch\Application\Services\WatchQuotaPolicy;
use Watch\Application\Services\WatchSourceFactory;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Infrastructure\Security\WatchUrlGuard;

final class CreateWatchCommandHandler
{
    public function __construct(
        private WatchRepositoryInterface $watches,
        private WatchSourceRepositoryInterface $sources,
        private WatchUrlGuard $urls,
        private WatchQuotaPolicy $quotas,
    ) {
    }

    public function handle(CreateWatchCommand $command): WatchEntity
    {
        if ($command->mode === WatchMode::URL && $command->urls === []) {
            throw new InvalidArgumentException('Une veille par URL exige au moins une URL.');
        }

        $validatedUrls = $this->validatedUrls($command->urls);
        $config = $command->options->config;
        $primaryUrls = $this->primaryUrls($config['primary_urls'] ?? [], $validatedUrls);
        $config['primary_urls'] = array_keys($primaryUrls);
        $persist = fn (): WatchEntity => $this->persist($command, $config, $validatedUrls, $primaryUrls);

        return $this->quotas->withinActiveWatchSlot($command->folder->getWorkspace(), $persist);
    }

    /**
     * @param list<string> $urls
     * @return array<string,string>
     */
    private function validatedUrls(array $urls): array
    {
        $validatedUrls = [];
        foreach (array_values(array_unique($urls)) as $url) {
            $validated = $this->urls->validate($url)->url;
            $validatedUrls[$validated] = $validated;
        }

        return $validatedUrls;
    }

    /**
     * @param mixed $requested
     * @param array<string,string> $validatedUrls
     * @return array<string,bool>
     */
    private function primaryUrls(mixed $requested, array $validatedUrls): array
    {
        if (!is_array($requested)) {
            throw new InvalidArgumentException('Les sources officielles doivent être une liste d’URL surveillées.');
        }

        $primaryUrls = [];
        foreach (array_values(array_unique(array_map('strval', $requested))) as $url) {
            $validated = $this->urls->validate($url)->url;
            if (!isset($validatedUrls[$validated])) {
                throw new InvalidArgumentException(
                    'Chaque source officielle doit aussi figurer parmi les URL surveillées.'
                );
            }
            $primaryUrls[$validated] = true;
        }

        return $primaryUrls;
    }

    /**
     * @param array<string,mixed> $config
     * @param array<string,string> $validatedUrls
     * @param array<string,bool> $primaryUrls
     */
    private function persist(
        CreateWatchCommand $command,
        array $config,
        array $validatedUrls,
        array $primaryUrls,
    ): WatchEntity {
        $watch = new WatchEntity(
            $command->folder->getWorkspace(),
            $command->folder,
            $command->owner,
            $command->name,
            $command->mode,
            new WatchConfiguration(
                $command->topic,
                $command->options->frequencyMinutes,
                $command->options->timezone,
                $config,
                $command->options->objective,
            ),
        );
        $watch
            ->configureThresholds($command->options->minConfidence, $command->options->minNovelty)
            ->configureNotifications(
                $command->options->notifyUrgent,
                $command->options->digestEnabled,
                $command->options->digestTime,
            );
        $this->watches->add($watch);
        $this->persistSources($watch, $command, $validatedUrls, $primaryUrls);
        $this->watches->flush();

        return $watch;
    }

    /**
     * @param array<string,string> $validatedUrls
     * @param array<string,bool> $primaryUrls
     */
    private function persistSources(
        WatchEntity $watch,
        CreateWatchCommand $command,
        array $validatedUrls,
        array $primaryUrls,
    ): void {
        $factory = new WatchSourceFactory();
        foreach ($validatedUrls as $validated) {
            $source = isset($primaryUrls[$validated])
                ? $factory->primaryUrl($watch, $validated, 0.7)
                : $factory->url($watch, $validated, 0.7);
            $this->sources->add($source);
        }

        if ($command->mode !== WatchMode::URL && trim((string) $command->topic) !== '') {
            $this->sources->add(
                $factory->query(
                    $watch,
                    (string) $command->topic,
                ),
            );
        }
    }
}
