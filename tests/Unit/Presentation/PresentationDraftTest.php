<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Services\EditorDocumentFormatter;
use PHPUnit\Framework\TestCase;
use Presentation\Services\PresentationDraft;

/** The first draft of a project's presentation (22/11): the AI's Markdown, its creations put where it says. */
final class PresentationDraftTest extends TestCase
{
    private const ASSETS = [
        ['id' => 'folder:f:context', 'type' => 'folder_context', 'title' => 'Contexte', 'metadata' => ['text' => 'Une promo de Noël pour la boutique.']],
        ['id' => 'task:1', 'type' => 'task', 'title' => 'Créer les visuels', 'metadata' => ['status' => 'done', 'text' => '']],
        ['id' => 'link:a', 'type' => 'image', 'title' => 'Affiche', 'description' => 'Rouge et or', 'file_id' => 'file-a', 'metadata' => ['resource_id' => 'item-a']],
        ['id' => 'link:b', 'type' => 'video', 'title' => 'Teaser', 'metadata' => ['file_id' => 'file-b', 'cover_file_id' => 'cover-b']],
        ['id' => 'link:c', 'type' => 'image', 'title' => 'Encore en cours', 'metadata' => []],
    ];

    public function testThePromptCarriesTheProjectAndNumbersTheCreationsItMayShow(): void
    {
        $media = PresentationDraft::media(self::ASSETS);
        self::assertSame(['link:a', 'link:b'], array_column($media, 'id'), 'a creation without a file is not shown');

        $prompt = PresentationDraft::prompt('update', 'Promo de Noël', 'Où on en est · Promo de Noël', self::ASSETS, $media, 'fr-FR');
        self::assertStringContainsString('fr-FR', $prompt);
        self::assertStringContainsString('Une promo de Noël pour la boutique.', $prompt);
        self::assertStringContainsString('Task « Créer les visuels » — status: done', $prompt);
        self::assertStringContainsString('[[M1]] image « Affiche » — Rouge et or', $prompt);
        self::assertStringContainsString('[[M2]] video « Teaser »', $prompt);
    }

    public function testEachMarkerBecomesItsCreationOnce(): void
    {
        $media = PresentationDraft::media(self::ASSETS);
        $blocks = PresentationDraft::blocks("```markdown\n## Ce qui est fait\nLes visuels sont prêts. [[M2]]\n\n[[M1]]\n\n[[M1]]\n\n[[M9]]\n```", $media, 'update', new EditorDocumentFormatter());

        self::assertSame(['header', 'paragraph', 'avataworkAsset', 'avataworkAsset'], array_column($blocks, 'type'));
        self::assertSame('video', $blocks[2]['data']['asset_type']);
        self::assertSame(['file-b', 'cover-b'], [$blocks[2]['data']['file_id'], $blocks[2]['data']['cover_file_id']]);
        self::assertSame(['image', 'image-feature', 'file-a', 'item-a'], [
            $blocks[3]['data']['asset_type'], $blocks[3]['data']['layout'], $blocks[3]['data']['file_id'], $blocks[3]['data']['library_item_id'],
        ]);
    }

    public function testAShowcaseWithoutMarkersShowsEveryCreationAtTheEnd(): void
    {
        $blocks = PresentationDraft::blocks('Voici nos créations.', PresentationDraft::media(self::ASSETS), 'showcase', new EditorDocumentFormatter());

        self::assertSame(['paragraph', 'avataworkAsset', 'avataworkAsset'], array_column($blocks, 'type'));
        self::assertSame([], PresentationDraft::blocks("  \n", [], 'update', new EditorDocumentFormatter()), 'nothing written: the template stands in');
    }

    public function testThePageOpensOnThePresentationsTitle(): void
    {
        $blocks = PresentationDraft::titled([
            ['type' => 'header', 'data' => ['text' => 'Faire le point', 'level' => 1]],
            ['type' => 'paragraph', 'data' => ['text' => 'Tout avance.']],
        ], 'Où on en est · Promo');

        self::assertSame(['Où on en est · Promo', 'Tout avance.'], array_map(static fn (array $b): string => $b['data']['text'], $blocks));
        self::assertSame(1, $blocks[0]['data']['level']);
        self::assertSame('Où on en est · Promo', PresentationDraft::titled([], 'Où on en est · Promo')[0]['data']['text']);
    }

    /** 22/11: without the AI, « Nos créations » still shows the creations, under the template's first section. */
    public function testWithoutTheAiTheTemplateStillShowsTheCreations(): void
    {
        $blocks = PresentationDraft::withMedia([
            ['type' => 'header', 'data' => ['text' => 'Nos créations', 'level' => 1]],
            ['type' => 'paragraph', 'data' => ['text' => 'Un mot sur ce que vous montrez.']],
            ['type' => 'header', 'data' => ['text' => 'Images', 'level' => 2]],
            ['type' => 'paragraph', 'data' => ['text' => '']],
            ['type' => 'header', 'data' => ['text' => 'Vidéos', 'level' => 2]],
        ], PresentationDraft::media(self::ASSETS));

        self::assertSame(['header', 'paragraph', 'header', 'avataworkAsset', 'avataworkAsset', 'header'], array_column($blocks, 'type'));
        self::assertSame([['type' => 'header', 'data' => ['text' => 'T', 'level' => 1]]], PresentationDraft::withMedia([['type' => 'header', 'data' => ['text' => 'T', 'level' => 1]]], []));
    }
}
