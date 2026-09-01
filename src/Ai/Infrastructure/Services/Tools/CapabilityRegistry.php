<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Billing\Domain\ValueObjects\PlanConfig;

final class CapabilityRegistry
{
    /**
     * @return array<string,array{
     *     label:string,
     *     description:string,
     *     icon:string,
     *     tool_keys:array<int,string>,
     *     requires_context:bool,
     *     plan_key:null|string,
     *     feature_key:null|string
     * }>
     */
    public function all(): array
    {
        return [
            'assistant_knowledge' => [
                'label' => 'Assistant knowledge',
                'description' => 'Search the assistant knowledge base.',
                'icon' => 'database',
                'tool_keys' => [KnowledgeBase::LOOKUP_KEY],
                'requires_context' => true,
                'plan_key' => null,
                'feature_key' => null,
            ],
            'uploaded_files' => [
                'label' => 'Uploaded files',
                'description' => 'Search files attached to the current message.',
                'icon' => 'paperclip',
                'tool_keys' => [EmbeddingSearch::LOOKUP_KEY],
                'requires_context' => true,
                'plan_key' => EmbeddingSearch::LOOKUP_KEY,
                'feature_key' => EmbeddingSearch::LOOKUP_KEY,
            ],
            'work_folder_context' => [
                'label' => 'Work folder context',
                'description' => 'Read the selected work folder context.',
                'icon' => 'folder',
                'tool_keys' => [WorkFolderContext::LOOKUP_KEY],
                'requires_context' => true,
                'plan_key' => null,
                'feature_key' => null,
            ],
            'editor_document_context' => [
                'label' => 'Editor document context',
                'description' => 'Read the selected editor document context.',
                'icon' => 'file-text',
                'tool_keys' => [EditorDocumentContext::LOOKUP_KEY],
                'requires_context' => true,
                'plan_key' => null,
                'feature_key' => null,
            ],
            'google_search' => [
                'label' => 'Google search',
                'description' => 'Search the web with Google.',
                'icon' => 'search',
                'tool_keys' => [GoogleSearch::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => GoogleSearch::LOOKUP_KEY,
                'feature_key' => GoogleSearch::LOOKUP_KEY,
            ],
            'web_search' => [
                'label' => 'Web search',
                'description' => 'Search the current web.',
                'icon' => 'world-search',
                'tool_keys' => [WebSearch::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => WebSearch::LOOKUP_KEY,
                'feature_key' => WebSearch::LOOKUP_KEY,
            ],
            'web_scrap' => [
                'label' => 'Web scraping',
                'description' => 'Read content from a web page.',
                'icon' => 'globe',
                'tool_keys' => [WebScrap::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => WebScrap::LOOKUP_KEY,
                'feature_key' => WebScrap::LOOKUP_KEY,
            ],
            'web_read' => [
                'label' => 'Web reading',
                'description' => 'Read a public web page.',
                'icon' => 'world-www',
                'tool_keys' => [WebRead::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => WebRead::LOOKUP_KEY,
                'feature_key' => WebRead::LOOKUP_KEY,
            ],
            'web_extract' => [
                'label' => 'Web extraction',
                'description' => 'Extract structured JSON from public web pages.',
                'icon' => 'schema',
                'tool_keys' => [WebExtract::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => WebExtract::LOOKUP_KEY,
                'feature_key' => WebExtract::LOOKUP_KEY,
            ],
            'site_map' => [
                'label' => 'Site map',
                'description' => 'Preview URLs from a website before ingestion.',
                'icon' => 'sitemap',
                'tool_keys' => [SiteMap::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => SiteMap::LOOKUP_KEY,
                'feature_key' => SiteMap::LOOKUP_KEY,
            ],
            'site_crawl' => [
                'label' => 'Site crawl',
                'description' => 'Run a controlled multi-page ingestion crawl.',
                'icon' => 'route',
                'tool_keys' => [SiteCrawl::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => SiteCrawl::LOOKUP_KEY,
                'feature_key' => SiteCrawl::LOOKUP_KEY,
            ],
            'web_monitor' => [
                'label' => 'Web monitoring',
                'description' => 'Track changes on public web pages.',
                'icon' => 'radar',
                'tool_keys' => [WebMonitor::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => WebMonitor::LOOKUP_KEY,
                'feature_key' => WebMonitor::LOOKUP_KEY,
            ],
            'youtube' => [
                'label' => 'YouTube',
                'description' => 'Read YouTube video context.',
                'icon' => 'brand-youtube',
                'tool_keys' => [Youtube::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => Youtube::LOOKUP_KEY,
                'feature_key' => Youtube::LOOKUP_KEY,
            ],
            'generate_image' => [
                'label' => 'Image generation',
                'description' => 'Generate images.',
                'icon' => 'photo',
                'tool_keys' => [GenerateImage::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => GenerateImage::LOOKUP_KEY,
                'feature_key' => GenerateImage::LOOKUP_KEY,
            ],
            'generate_document' => [
                'label' => 'Document generation',
                'description' => 'Generate documents.',
                'icon' => 'file-plus',
                'tool_keys' => [GenerateDocument::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => GenerateDocument::LOOKUP_KEY,
                'feature_key' => GenerateDocument::LOOKUP_KEY,
            ],
            'generate_pdf' => [
                'label' => 'PDF generation',
                'description' => 'Generate PDF files.',
                'icon' => 'file-export',
                'tool_keys' => [GeneratePdf::LOOKUP_KEY],
                'requires_context' => false,
                'plan_key' => GeneratePdf::LOOKUP_KEY,
                'feature_key' => GeneratePdf::LOOKUP_KEY,
            ],
            'memory' => [
                'label' => 'Memory',
                'description' => 'Read, save, and use chat memory.',
                'icon' => 'brain',
                'tool_keys' => [
                    GetMemory::LOOKUP_KEY,
                    SaveMemory::LOOKUP_KEY,
                    ChatHistory::LOOKUP_KEY,
                ],
                'requires_context' => false,
                'plan_key' => 'memory',
                'feature_key' => 'memory',
            ],
        ];
    }

    /**
     * @param array<string,mixed> $featureTools
     * @return array<int,array{
     *     key:string,
     *     label:string,
     *     description:string,
     *     icon:string,
     *     tool_keys:array<int,string>,
     *     requires_context:bool,
     *     plan_key:null|string,
     *     feature_key:null|string,
     *     is_plan_allowed:bool,
     *     is_feature_enabled:bool,
     *     is_available:bool,
     *     unavailable_reason:null|string
     * }>
     */
    public function allForPlan(
        ?PlanConfig $planConfig = null,
        array $featureTools = [],
        bool $ignorePlan = false
    ): array {
        $capabilities = [];

        foreach ($this->all() as $key => $capability) {
            $planAllowed = $this->isPlanAllowed(
                $capability['plan_key'],
                $planConfig,
                $ignorePlan
            );
            $featureEnabled = $this->isFeatureEnabled(
                $capability['feature_key'],
                $featureTools
            );

            $capabilities[] = [
                'key' => $key,
                ...$capability,
                'is_plan_allowed' => $planAllowed,
                'is_feature_enabled' => $featureEnabled,
                'is_available' => $planAllowed && $featureEnabled,
                'unavailable_reason' => match (true) {
                    !$featureEnabled => 'feature_disabled',
                    !$planAllowed => 'plan_not_allowed',
                    default => null,
                },
            ];
        }

        return $capabilities;
    }

    /**
     * @param array<string,mixed> $featureTools
     * @return array<int,string>
     */
    public function availableKeysForPlan(
        ?PlanConfig $planConfig = null,
        array $featureTools = [],
        bool $ignorePlan = false
    ): array {
        $keys = [];

        foreach ($this->allForPlan($planConfig, $featureTools, $ignorePlan) as $capability) {
            if ($capability['is_available']) {
                $keys[] = $capability['key'];
            }
        }

        return $keys;
    }

    /**
     * @return string[]
     */
    public function keys(): array
    {
        return array_keys($this->all());
    }

    public function has(string $capability): bool
    {
        return array_key_exists($capability, $this->all());
    }

    /**
     * @param null|array<int,mixed> $capabilities
     * @return null|array<int,string>
     */
    public function normalize(?array $capabilities): ?array
    {
        if ($capabilities === null) {
            return null;
        }

        $normalized = [];
        foreach ($capabilities as $capability) {
            if (!is_string($capability)) {
                continue;
            }

            $capability = trim($capability);
            if ($capability === '' || !$this->has($capability)) {
                continue;
            }

            $normalized[$capability] = $capability;
        }

        return array_values($normalized);
    }

    /**
     * @param null|array<int,string> $capabilities
     * @return null|array<int,string>
     */
    public function toolKeysFor(?array $capabilities): ?array
    {
        if ($capabilities === null) {
            return null;
        }

        $toolKeys = [];
        $all = $this->all();

        foreach ($this->normalize($capabilities) ?? [] as $capability) {
            foreach ($all[$capability]['tool_keys'] as $toolKey) {
                $toolKeys[$toolKey] = $toolKey;
            }
        }

        return array_values($toolKeys);
    }

    private function isPlanAllowed(
        ?string $planKey,
        ?PlanConfig $planConfig,
        bool $ignorePlan
    ): bool {
        if ($ignorePlan || $planKey === null) {
            return true;
        }

        if ($planConfig === null) {
            return false;
        }

        return (bool) ($planConfig->tools[$planKey] ?? false);
    }

    /**
     * @param array<string,mixed> $featureTools
     */
    private function isFeatureEnabled(?string $featureKey, array $featureTools): bool
    {
        if ($featureKey === null) {
            return true;
        }

        $default = in_array(
            $featureKey,
            [GenerateDocument::LOOKUP_KEY, GeneratePdf::LOOKUP_KEY],
            true
        );

        $value = $featureTools[$featureKey] ?? null;

        if (is_array($value) && array_key_exists('is_enabled', $value)) {
            return (bool) $value['is_enabled'];
        }

        if (is_bool($value)) {
            return $value;
        }

        return $default;
    }
}
