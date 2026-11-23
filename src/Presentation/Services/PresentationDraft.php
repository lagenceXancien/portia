<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\UsagePart;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\WorkspaceCreditLedger;
use Billing\Domain\ValueObjects\CreditCount;
use ClientPresentation\Application\Services\ClientPresentationAssetProvider;
use ClientPresentation\Application\Services\ClientPresentationTemplateCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * The first draft of a project's presentation (Yves, 22/11): the person picks what it is for, the AI writes it from
 * the project (its summary, its tasks, its creations) and places the creations it shows; the person rereads, then
 * shares. Without the AI (no model, no credit), the template of that goal, to fill by hand.
 */
class PresentationDraft
{
    /** What a presentation is for, and the template it falls back to. */
    public const GOALS = ['update' => 'progress_report', 'showcase' => 'asset_gallery', 'proposal' => 'client_proposal', 'blank' => null];
    private const MEDIA = ['image', 'video', 'audio', 'composition', 'speech', 'isolated_voice'];
    private const MAX_MEDIA = 24;

    public function __construct(
        private ClientPresentationAssetProvider $assets,
        private ClientPresentationTemplateCatalog $templates,
        private EditorDocumentFormatter $formatter,
        private AiServiceFactoryInterface $factory,
        private WorkspaceModelAccessService $modelAccess,
        private EntityManagerInterface $em,
        private EventDispatcherInterface $events,
        private ?BillingService $billing = null,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
    ) {
    }

    /** @return array{content: array<string,mixed>, written: bool, credits: float} written: false when the template stands in */
    public function write(WorkFolderEntity $folder, UserEntity $user, string $goal, string $title): array
    {
        if ($goal === 'blank') {
            return ['content' => self::value([self::block('header', ['text' => $title, 'level' => 1]), self::block('paragraph', ['text' => ''])]), 'written' => true, 'credits' => 0.0];
        }
        $assets = $this->assets->assetsForFolder($folder, $user);
        $media = self::media($assets);
        $credits = 0.0;
        try {
            [$markdown, $credits] = $this->complete(self::prompt($goal, $folder->getName(), $title, $assets, $media, $user->getLanguage()->value), $folder);
            $blocks = self::blocks($markdown, $media, $goal, $this->formatter);
            if ($blocks !== []) {
                return ['content' => self::value(self::titled($blocks, $title)), 'written' => true, 'credits' => $credits];
            }
        } catch (Throwable $error) {
            error_log('presentation draft: ' . $error->getMessage());
        }
        $template = $this->templates->content((string) self::GOALS[$goal]) ?? self::value([]);
        $template['blocks'] = self::titled($template['blocks'], $title);
        if ($goal === 'showcase') {
            $template['blocks'] = self::withMedia($template['blocks'], $media);
        }

        return ['content' => $template, 'written' => false, 'credits' => $credits];
    }

    /**
     * Without the AI, « Nos créations » still shows the project's creations (22/11): under the
     * template's first section heading, else right after the title.
     */
    public static function withMedia(array $blocks, array $media): array
    {
        if ($media === []) {
            return $blocks;
        }
        $at = 1;
        foreach ($blocks as $i => $block) {
            if ($i > 0 && ($block['type'] ?? '') === 'header') {
                $at = $i + 1;
                // The template's hint under that heading (« Déposez ici… ») gives way to the creations.
                if (($blocks[$at]['type'] ?? '') === 'paragraph') {
                    array_splice($blocks, $at, 1);
                }
                break;
            }
        }
        array_splice($blocks, $at, 0, array_map(static fn (array $asset): array => self::block('avataworkAsset', self::assetData($asset)), $media));

        return $blocks;
    }

    /** The page opens on the presentation's title: the public page shows that heading as its own (22/11). */
    public static function titled(array $blocks, string $title): array
    {
        if (($blocks[0]['type'] ?? '') === 'header' && (int) ($blocks[0]['data']['level'] ?? 0) === 1) {
            array_shift($blocks);
        }

        return [self::block('header', ['text' => $title, 'level' => 1]), ...$blocks];
    }

    /** The creations a presentation can show, numbered for the AI. @return list<array<string,mixed>> */
    public static function media(array $assets): array
    {
        $media = array_values(array_filter($assets, static fn (array $asset): bool => in_array($asset['type'] ?? '', self::MEDIA, true)
            && (($asset['file_id'] ?? $asset['metadata']['file_id'] ?? '') !== '')));

        return array_slice($media, 0, self::MAX_MEDIA);
    }

    public static function prompt(string $goal, string $project, string $title, array $assets, array $media, string $language): string
    {
        $aim = match ($goal) {
            'update' => 'A progress update: a short summary, what is done, what is in progress, what waits for an answer from the reader.',
            'showcase' => 'A showcase of the creations: a short introduction, then the creations grouped in a sensible order, each with one or two lines saying what it is and why it matters.',
            default => 'A proposal: the need, what is proposed, the timeline, and the decision expected from the reader.',
        };
        $lines = [];
        foreach ($assets as $asset) {
            $type = (string) ($asset['type'] ?? '');
            $text = trim(mb_substr((string) ($asset['metadata']['text'] ?? $asset['description'] ?? ''), 0, 600));
            if ($type === 'folder_context') {
                $lines[] = "Project summary:\n" . $text;
            } elseif ($type === 'task') {
                $lines[] = '- Task « ' . $asset['title'] . ' » — status: ' . ($asset['metadata']['status'] ?? '') . ($text !== '' ? ' — ' . $text : '');
            } elseif (!in_array($type, self::MEDIA, true) && $type !== 'work_folder' && $text !== '') {
                $lines[] = '- Document « ' . $asset['title'] . ' »: ' . $text;
            }
        }
        $shown = [];
        foreach ($media as $index => $asset) {
            $shown[] = '[[M' . ($index + 1) . ']] ' . $asset['type'] . ' « ' . $asset['title'] . ' »'
                . (trim((string) ($asset['description'] ?? '')) !== '' ? ' — ' . mb_substr(trim((string) $asset['description']), 0, 200) : '');
        }

        return "You write the presentation of a project, a web page another person will read: a client, a manager, a partner.\n"
            . "Language: write in the language whose code is {$language}, with all its accents.\n"
            . "Purpose: {$aim}\n"
            . "Title: {$title} (already shown above the page: do not repeat it).\n\n"
            . "Output contract:\n- Return only Markdown: ## headings, short paragraphs, - lists. No code fences, no preamble.\n"
            . "- Use only facts from the project below; never invent figures, dates, names or prices. Where something is missing, say it briefly or leave it out.\n"
            . "- To show a creation, put its marker alone on its own line, exactly as given (e.g. [[M2]]). Use each marker at most once.\n"
            . "- Address the reader directly, warmly and clearly; no internal jargon, no mention of tasks' technical statuses.\n"
            . "- Keep it under 400 words of text.\n\n"
            . "Project « {$project} »:\n" . ($lines !== [] ? implode("\n", $lines) : '(nothing written yet)') . "\n\n"
            . "Creations you may show:\n" . ($shown !== [] ? implode("\n", $shown) : '(none)');
    }

    /** The Markdown as blocks, each marker replaced by its creation; a showcase without any shows them all at the end. */
    public static function blocks(string $markdown, array $media, string $goal, EditorDocumentFormatter $formatter): array
    {
        $markdown = trim(preg_replace('/^```(?:markdown)?\s*|\s*```$/', '', trim($markdown)) ?? '');
        if ($markdown === '') {
            return [];
        }
        // A marker on its own line becomes its own paragraph, whatever the model put around it.
        $markdown = preg_replace('/[ \t]*(\[\[M\d+\]\])[ \t]*/', "\n\n$1\n\n", $markdown) ?? $markdown;
        $blocks = [];
        $used = [];
        foreach ($formatter->markdownToEditorValue($markdown)['blocks'] ?? [] as $block) {
            $text = trim(strip_tags((string) ($block['data']['text'] ?? '')));
            if (($block['type'] ?? '') === 'paragraph' && preg_match('/^\[\[M(\d+)\]\]$/', $text, $match)) {
                $asset = $media[(int) $match[1] - 1] ?? null;
                if ($asset !== null && !isset($used[$match[1]])) {
                    $used[$match[1]] = true;
                    $blocks[] = self::block('avataworkAsset', self::assetData($asset));
                }
                continue;
            }
            $blocks[] = $block;
        }
        if ($goal === 'showcase' && $used === []) {
            foreach ($media as $asset) {
                $blocks[] = self::block('avataworkAsset', self::assetData($asset));
            }
        }

        return $blocks;
    }

    /** A media block's data, as the editor builds it from a project's creation. */
    public static function assetData(array $asset): array
    {
        $meta = is_array($asset['metadata'] ?? null) ? $asset['metadata'] : [];
        $type = in_array($asset['type'], ['composition', 'speech', 'isolated_voice'], true) ? 'audio' : (string) $asset['type'];

        return array_filter([
            'block_id' => 'asset-' . bin2hex(random_bytes(6)),
            'asset_id' => (string) ($asset['id'] ?? ''),
            'library_item_id' => $meta['library_item_id'] ?? $meta['resource_id'] ?? null,
            'asset_type' => $type,
            'presentation_mode' => 'media',
            'layout' => $type === 'image' ? 'image-feature' : 'card',
            'title' => (string) ($asset['title'] ?? ''),
            'caption' => (string) ($asset['description'] ?? ''),
            'thumbnail_url' => $asset['thumbnail_url'] ?? null,
            'preview_url' => $asset['preview_url'] ?? null,
            'file_id' => $asset['file_id'] ?? $meta['file_id'] ?? null,
            'cover_file_id' => $asset['cover_file_id'] ?? $meta['cover_file_id'] ?? null,
            'width' => $asset['width'] ?? $meta['width'] ?? null,
            'height' => $asset['height'] ?? $meta['height'] ?? null,
            'source' => (string) ($asset['source'] ?? 'library_item'),
        ], static fn ($value) => $value !== null && $value !== '');
    }

    /**
     * The model's answer and what it cost, billed to the workspace as the editors' AI is.
     *
     * @return array{0: string, 1: float}
     */
    private function complete(string $prompt, WorkFolderEntity $folder): array
    {
        $workspace = $folder->getWorkspace();
        $model = $this->model($workspace);
        $this->billing?->assertCanConsume($workspace, $model);
        $service = $this->factory->create(CompletionServiceInterface::class, $model);
        $generator = $service->generateCompletion($model, ['prompt' => $prompt, 'temperature' => 0.4, 'reasoning' => false]);
        // Text pieces and the cost, as the newer streams send them, or chunks as the older do.
        $text = '';
        $streamed = null;
        foreach ($generator as $chunk) {
            if ($chunk instanceof TextDeltaPart) {
                $text .= $chunk->delta;
            } elseif ($chunk instanceof UsagePart) {
                $streamed = $chunk->cost;
            } elseif ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                $text .= $chunk->data->value;
            }
        }
        $cost = $streamed ?? $generator->getReturn();
        if ($cost instanceof CreditCount) {
            (new WorkspaceCreditLedger($this->em))->apply($workspace, fn () => $workspace->deductCredit($cost, $this->negativeBalance));
            $this->events->dispatch(new CreditUsageEvent($workspace, $cost));
            $this->em->flush();
        }

        return [$text, $cost instanceof CreditCount ? (float) $cost->value : 0.0];
    }

    /** The editors' model: the first text model the workspace may use. */
    private function model(\Workspace\Domain\Entities\WorkspaceEntity $workspace): Model
    {
        foreach ($this->modelAccess->getAccessibleKeys($workspace, 'llm') as $key) {
            if (is_string($key) && trim($key) !== '') {
                return new Model(trim($key));
            }
        }

        return new Model('openrouter/openai/gpt-6-luna');
    }

    private static function block(string $type, array $data): array
    {
        return ['id' => $type . '-' . bin2hex(random_bytes(6)), 'type' => $type, 'data' => $data];
    }

    private static function value(array $blocks): array
    {
        return ['time' => (int) floor(microtime(true) * 1000), 'blocks' => $blocks, 'version' => '2.0.0'];
    }
}
