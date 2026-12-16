<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Domain\Entities\LinkUnitEntity;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;

final class WebIngestionPageService
{
    public function __construct(
        private WebResearchUrlGuard $urlGuard,
        private WebIngestionSourceService $sources,
        private WebIngestionEmbeddingService $embeddings,
    ) {
    }

    public function assertPublicUrl(string $url): string
    {
        return $this->urlGuard->assertPublicHttpUrl($url);
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $metadata
     * @param array<string,array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * }> $linkedSources
     * @return array<string,mixed>
     */
    public function ingestWithSettledReadCharge(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        array $data,
        array $metadata,
        int $providerCredits,
        CreditCount $readCost,
        array &$linkedSources,
    ): array {
        return $this->ingest(
            $folder,
            $user,
            $url,
            $data,
            $metadata,
            $readCost,
            $providerCredits,
            $linkedSources,
        );
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $metadata
     * @param array<string,array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * }> $linkedSources
     * @return array<string,mixed>
     */
    public function ingestWithoutReadCharge(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        array $data,
        array $metadata,
        array &$linkedSources,
    ): array {
        return $this->ingest(
            $folder,
            $user,
            $url,
            $data,
            $metadata,
            new CreditCount(0),
            linkedSources: $linkedSources,
        );
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $metadata
     * @param null|array<string,array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * }> $linkedSources
     * @return array<string,mixed>
     */
    private function ingest(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        array $data,
        array $metadata,
        CreditCount $readCost,
        int $providerCredits = 0,
        ?array &$linkedSources = null,
    ): array {
        $url = $this->urlGuard->assertPublicHttpUrl($url);
        $linkedSources ??= $this->sources->linkedSources($folder);
        $canonicalUrl = $this->sources->canonicalUrl($url);
        $existing = $linkedSources[$canonicalUrl] ?? null;
        $title = $this->title($data);
        $content = $this->content($data);
        $contentHash = $content === '' ? null : hash('sha256', $content);
        $source = $this->sources->source(
            $folder,
            $user,
            $url,
            $title,
            $existing,
        );
        $link = $this->sources->persist(
            $folder,
            $user,
            $source,
            $url,
            $title,
            $contentHash,
            $metadata,
            $existing,
        );
        $linkedSources[$canonicalUrl] = [
            'source' => $source,
            'link' => $link,
        ];
        // The source identity and content intent must be durable before the
        // embedding egress. A crash after settlement can then only replay the
        // same source id; it cannot create an orphan vector for a discarded
        // in-memory entity.
        $this->sources->flush();
        $spentBefore = $existing === null ? 0.0 : (float) $source->getCost()->value;
        $embeddingCost = $this->embeddings->embed(
            $folder->getWorkspace(),
            $source,
            $content,
            (string) (
                $metadata['embedding_correlation']
                ?? $metadata['provider_job_id']
                ?? $metadata['idempotency_key']
                ?? ''
            ),
            $canonicalUrl,
        );
        // What the page cost to read and index, added to what it cost before: its project counts it (« Projets »,
        // 19/11). The embedding alone overwrote it, the read was nowhere.
        $source->setCost(new CreditCount($spentBefore + (float) $readCost->value + (float) $embeddingCost->value));

        return [
            'url' => $url,
            'status' => $existing === null ? 'created' : 'updated',
            'source_id' => (string) $source->getId(),
            'link_id' => (string) $link->getId(),
            'title' => $source->getTitle()->value,
            'provider_credits_used' => $providerCredits,
            'read_credits_charged' => $readCost->value,
            'embedding_credits_used' => $embeddingCost->value,
        ];
    }

    /** @param array<string,mixed> $data */
    private function title(array $data): string
    {
        return trim((string) (
            $data['metadata']['title']
            ?? $data['title']
            ?? ''
        ));
    }

    /** @param array<string,mixed> $data */
    private function content(array $data): string
    {
        return trim((string) (
            $data['markdown']
            ?? $data['summary']
            ?? $data['content']
            ?? ''
        ));
    }
}
