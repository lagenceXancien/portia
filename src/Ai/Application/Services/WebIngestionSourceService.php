<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Visibility;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Domain\ValueObjects\Title;
use Dataset\Domain\ValueObjects\Url;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

final class WebIngestionSourceService
{
    public function __construct(
        private DataUnitRepositoryInterface $dataUnits,
        private WorkFolderLinkRepositoryInterface $links,
    ) {
    }

    /**
     * @return array<string,array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * }>
     */
    public function linkedSources(WorkFolderEntity $folder): array
    {
        $sources = [];
        $folderLinks = $this->links
            ->filterByFolder($folder)
            ->filterFolderLevel()
            ->filterByType(WorkFolderLinkType::SOURCE);

        foreach ($folderLinks as $link) {
            $this->appendLinkedSource($sources, $link);
        }

        return $sources;
    }

    /**
     * @param null|array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * } $existing
     */
    public function source(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        string $title,
        ?array $existing,
    ): LinkUnitEntity {
        $source = $existing['source'] ?? null;
        if (!$source instanceof LinkUnitEntity) {
            $source = new LinkUnitEntity(new Url($url));
            $source->setOwner($folder->getWorkspace(), $user);
        }
        $source->setVisibility(Visibility::PRIVATE);
        if ($title !== '') {
            $source->setTitle(new Title($title));
        }

        return $source;
    }

    /**
     * @param array<string,mixed> $metadata
     * @param null|array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * } $existing
     */
    public function persist(
        WorkFolderEntity $folder,
        UserEntity $user,
        LinkUnitEntity $source,
        string $url,
        string $title,
        ?string $contentHash,
        array $metadata,
        ?array $existing,
    ): WorkFolderLinkEntity {
        if ($existing === null) {
            $this->dataUnits->add($source);
        }

        $link = $existing['link'] ?? new WorkFolderLinkEntity(
            $folder,
            WorkFolderLinkType::SOURCE,
            $source->getId(),
            $user,
        );
        $link->setTitle($title !== '' ? $title : null);
        $link->setMetadata($this->metadata(
            $link,
            $url,
            $contentHash,
            $metadata,
        ));

        if ($existing === null) {
            $this->links->add($link);
        }

        return $link;
    }

    public function flush(): void
    {
        $this->dataUnits->flush();
    }

    public function canonicalUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host'])) {
            return strtolower(trim($url));
        }

        return strtolower((string) $parts['host'])
            . rtrim((string) ($parts['path'] ?? ''), '/');
    }

    /**
     * @param array<string,array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * }> $sources
     */
    private function appendLinkedSource(
        array &$sources,
        mixed $link,
    ): void {
        if (!$link instanceof WorkFolderLinkEntity) {
            return;
        }

        try {
            $unit = $this->dataUnits->ofId($link->getResourceId());
        } catch (DataUnitNotFoundException) {
            return;
        }

        if (!$unit instanceof LinkUnitEntity) {
            return;
        }

        $sources[$this->canonicalUrl($unit->getUrl()->value)] = [
            'source' => $unit,
            'link' => $link,
        ];
    }

    /**
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    private function metadata(
        WorkFolderLinkEntity $link,
        string $url,
        ?string $contentHash,
        array $metadata,
    ): array {
        return array_filter([
            ...($link->getMetadata() ?? []),
            'origin' => $metadata['origin'] ?? 'web_import',
            'source_url' => $url,
            'provider_job_id' => $metadata['provider_job_id'] ?? null,
            'monitor_id' => $metadata['monitor_id'] ?? null,
            'changed_at' => $metadata['changed_at'] ?? null,
            'imported_at' => date(DATE_ATOM),
            'content_hash' => $contentHash,
        ], static fn(mixed $value): bool => $value !== null);
    }
}
