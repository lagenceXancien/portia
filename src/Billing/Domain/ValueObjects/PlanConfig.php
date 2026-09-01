<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\PlanConfig\ChatConfig;
use Billing\Domain\ValueObjects\PlanConfig\ClassifierConfig;
use Billing\Domain\ValueObjects\PlanConfig\CoachConfig;
use Billing\Domain\ValueObjects\PlanConfig\CoderConfig;
use Billing\Domain\ValueObjects\PlanConfig\ComposerConfig;
use Billing\Domain\ValueObjects\PlanConfig\ImagineConfig;
use Billing\Domain\ValueObjects\PlanConfig\TitlerConfig;
use Billing\Domain\ValueObjects\PlanConfig\TranscriberConfig;
use Billing\Domain\ValueObjects\PlanConfig\VideoConfig;
use Billing\Domain\ValueObjects\PlanConfig\VisualStudioConfig;
use Billing\Domain\ValueObjects\PlanConfig\VoiceIsolatorConfig;
use Billing\Domain\ValueObjects\PlanConfig\VoiceOverConfig;
use Billing\Domain\ValueObjects\PlanConfig\WriterConfig;
use JsonSerializable;
use Override;

class PlanConfig implements JsonSerializable
{
    public readonly WriterConfig $writer;
    public readonly CoderConfig $coder;
    public readonly ImagineConfig $imagine;
    public readonly TranscriberConfig $transcriber;
    public readonly VoiceOverConfig $voiceover;
    public readonly TitlerConfig $titler;
    public readonly ChatConfig $chat;
    public readonly VoiceIsolatorConfig $voiceIsolator;
    public readonly ClassifierConfig $classifier;
    public readonly ComposerConfig $composer;
    public readonly VideoConfig $video;
    public readonly VisualStudioConfig $visualStudio;
    public readonly CoachConfig $coach;

    /** @var null|array<string,bool> null = all models allowed */
    public readonly ?array $models;

    /** @var array<string,bool> */
    public readonly array $tools;

    /** @var null|array<string> */
    public readonly ?array $assistants;

    /** @var null|array<string> */
    public readonly ?array $presets;

    /** @var array<string, array> */
    public readonly array $extensions;

    public function __construct(?array $data = null)
    {
        $data = $data ?? [];

        $this->writer = new WriterConfig(
            $data['writer']['is_enabled'] ?? false,
            new Model($data['writer']['model'] ?? 'gpt-4'),
            $this->nullableInt(
                $data['writer']['custom_templates_limit']
                    ?? $data['writer']['customTemplatesLimit']
                    ?? null
            ),
            (bool) (
                $data['writer']['workspace_templates_enabled']
                    ?? $data['writer']['workspaceTemplatesEnabled']
                    ?? false
            )
        );

        $this->coder = new CoderConfig(
            $data['coder']['is_enabled'] ?? false,
            new Model($data['coder']['model'] ?? 'gpt-4')
        );

        $this->imagine = new ImagineConfig(
            $data['imagine']['is_enabled'] ?? false
        );

        $this->transcriber = new TranscriberConfig(
            $data['transcriber']['is_enabled'] ?? false
        );

        $this->voiceover = new VoiceOverConfig(
            $data['voiceover']['is_enabled'] ?? false,
            isset($data['voiceover']['clone_cap'])
                ? (int) $data['voiceover']['clone_cap'] : null
        );

        $this->titler = new TitlerConfig(
            new Model($data['titler']['model'] ?? 'gpt-4')
        );

        $this->chat = new ChatConfig(
            $data['chat']['is_enabled'] ?? false,
            isset($data['chat']['custom_assistants_cap'])
                ? (int) $data['chat']['custom_assistants_cap'] : null,
            (bool) ($data['chat']['temporary_chat'] ?? false)
        );

        $this->voiceIsolator = new VoiceIsolatorConfig(
            $data['voice_isolator']['is_enabled'] ?? false
        );

        $this->classifier = new ClassifierConfig(
            $data['classifier']['is_enabled'] ?? false
        );

        $this->composer = new ComposerConfig(
            $data['composer']['is_enabled'] ?? false
        );

        $this->video = new VideoConfig(
            $data['video']['is_enabled'] ?? false
        );

        $this->visualStudio = new VisualStudioConfig(
            $data['visual_studio']['is_enabled'] ?? true
        );

        $this->coach = new CoachConfig(
            $data['coach']['is_enabled'] ?? true,
            isset($data['coach']['monthly_cost_cap'])
                ? (float) $data['coach']['monthly_cost_cap'] : null
        );

        if (array_key_exists('models', $data) && $data['models'] === null) {
            $this->models = null;
        } elseif (isset($data['models']) && is_array($data['models'])) {
            $models = [];
            foreach ($data['models'] as $model => $enabled) {
                $models[$model] = (bool) $enabled;
            }
            $this->models = $models;
        } else {
            $this->models = null;
        }

        $chatToolsEnabled = $data['chat']['is_enabled'] ?? false;
        $tools = [
            'embedding_search' => false,
            'web_search' => false,
            'google_search' => false,
            'youtube' => false,
            'web_read' => false,
            'web_extract' => false,
            'web_scrap' => false,
            'site_map' => false,
            'site_crawl' => false,
            'web_monitor' => false,
            'generate_image' => false,
            'memory' => false,
            'generate_document' => $chatToolsEnabled,
            'generate_pdf' => $chatToolsEnabled,
        ];

        foreach ($tools as $tool => $enabled) {
            $stored = $data['tools'][$tool] ?? null;

            if (
                in_array($tool, [
                    'generate_document',
                    'generate_pdf',
                ], true)
            ) {
                $tools[$tool] = $stored === null
                    ? (bool) $chatToolsEnabled
                    : (bool) $stored;

                continue;
            }

            $tools[$tool] = (bool) ($stored ?? false);
        }

        if (!array_key_exists('web_search', $data['tools'] ?? [])) {
            $tools['web_search'] = (bool) ($data['tools']['google_search'] ?? false);
        }

        if (!array_key_exists('web_read', $data['tools'] ?? [])) {
            $tools['web_read'] = (bool) ($data['tools']['web_scrap'] ?? false);
        }

        $this->tools = $tools;

        $this->assistants = isset($data['assistants']) && is_array($data['assistants'])
            ? array_filter(
                $data['assistants'],
                fn($assistant) =>  is_string($assistant)
            ) : null;

        $this->presets = isset($data['presets']) && is_array($data['presets'])
            ? array_filter(
                $data['presets'],
                fn($assistant) =>  is_string($assistant)
            ) : null;

        $this->extensions = isset($data['extensions']) && is_array($data['extensions'])
            ? $data['extensions']
            : [];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'writer' => $this->writer,
            'coder' => $this->coder,
            'imagine' => $this->imagine,
            'transcriber' => $this->transcriber,
            'voiceover' => $this->voiceover,
            'chat' => $this->chat,
            'voice_isolator' => $this->voiceIsolator,
            'classifier' => $this->classifier,
            'composer' => $this->composer,
            'video' => $this->video,
            'visual_studio' => $this->visualStudio,
            'coach' => $this->coach,
            'titler' => $this->titler,
            'models' => $this->models,
            'tools' => $this->tools,
            'assistants' => $this->assistants,
            'presets' => $this->presets,
            'extensions' => (object) $this->extensions,
        ];
    }

    public function toArray(): array
    {
        return json_decode(json_encode($this), true);
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }
}
