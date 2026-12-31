<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * #439: the Studios have no Réglages pane any more, nor a workshop mode that
 * reopened it. Every setting is reached from the prompt bar: the chips, and a
 * labelled « More options » that opens the options window.
 */
final class StudioSettingsPaneRemovedTemplateTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function studioPages(): iterable
    {
        yield 'Image' => ['templates/app/imagine.twig', 'imagine'];
        yield 'Video' => ['templates/app/video.twig', 'video'];
    }

    /** @dataProvider studioPages */
    public function testTheStudioPageHasOnlyTheDetailsPane(string $template, string $studio): void
    {
        $html = $this->twig('{{ block("sidebar") }}')->render($template, $this->pageContext());

        self::assertStringContainsString('data-pane="details"', $html);
        self::assertStringNotContainsString('data-pane="settings"', $html);
        self::assertStringNotContainsString('studio-settings', $html, $studio . ' still includes the pane');
        self::assertSame(1, substr_count($html, 'data-pane='), $studio . ' has a pane besides Details');
    }

    public function testTheMusicPageHasOnlyTheDetailsPane(): void
    {
        $html = $this->twig('{{ block("sidebar") }}')->render('templates/app/composer.twig', [
            'config' => ['model' => ['registry' => ['directory' => []]]],
            'workspace' => ['subscription' => null],
            'option' => [],
            'composition' => null,
        ]);

        self::assertStringContainsString('data-pane="details"', $html);
        self::assertStringNotContainsString('data-pane="settings"', $html);
        self::assertSame(1, substr_count($html, 'data-pane='), 'Music has a pane besides Details');
    }

    public function testTheHeadBarKeepsThePromptEditorAloneWithoutTheSettingsButton(): void
    {
        // `brainstorm_module` on: the prompt editor renders, as on a page that opted into the panel.
        $html = $this->twig()->render('snippets/head/studio.twig', [
            'studio_atelier' => true,
            'brainstorm_module' => true,
        ]);

        self::assertMatchesRegularExpression('/<button[^>]*aria-label="Prompt editor"/', $html);
        // The « Studio tools » button and its menu are gone with the pane.
        self::assertStringNotContainsString('studio-tools', $html);
        self::assertStringNotContainsString('ti-adjustments-horizontal', $html);
        self::assertStringNotContainsString('role="menu"', $html);
        self::assertStringNotContainsString("togglePane('settings')", $html);
        self::assertStringNotContainsString('toggleAtelier', $html);
        self::assertStringNotContainsString('Workshop mode', $html);
        self::assertStringNotContainsString('Setup', $html);
        // No other way to the pane either: no toggled entry, no mention of its key.
        self::assertStringNotContainsString('menuitemcheckbox', $html);
        self::assertStringNotContainsString("'settings'", $html);
        self::assertStringNotContainsString('sidebar.open', $html);
    }

    public function testTheHeadBarShowsNoButtonAtAllWhereThePromptEditorIsOff(): void
    {
        $html = $this->twig()->render('snippets/head/studio.twig', ['brainstorm_module' => false]);

        // The member's star on the open creation (#451) is the one button the bar carries.
        $withoutStar = preg_replace(
            '#<template x-if="item && !activeTab && canFavorite\(item\)[^"]*">.*?</template>#s',
            '',
            $html
        );

        self::assertStringContainsString('data-testid="creation-favorite-head"', $html);
        self::assertStringNotContainsString('<button', (string) $withoutStar);
    }

    public function testTheBarOpensTheRestOfTheSettingsThroughALabelledChip(): void
    {
        $html = $this->twig()->render('snippets/composer-chips.twig', []);

        self::assertMatchesRegularExpression(
            '/<button[^>]*data-testid="studio-more-options"[^>]*>.*?<span>More options<\/span>.*?<\/button>/s',
            $html
        );
        self::assertMatchesRegularExpression(
            '/data-testid="studio-more-options"[^>]*>/',
            $html
        );
        $button = $this->buttonOf($html, 'studio-more-options');
        self::assertStringContainsString("modal.open('options')", $button);
        // A chip of the bar like the others (chip_class), and one that works.
        self::assertStringContainsString('px-2 h-7 text-xs font-medium rounded-lg', $button);
        self::assertStringNotContainsString('disabled', $button);
        self::assertStringNotContainsString('size-8', $button);
        // The gear alone, with its tooltip for a name, is gone.
        self::assertStringNotContainsString('Show model related options', $html);
    }

    public function testAHostedBarKeepsItsOwnOptionsWindow(): void
    {
        $html = $this->twig()->render('snippets/composer-chips.twig', ['studio_modal_prefix' => 'studio-']);

        self::assertStringContainsString("modal.open('studio-options')", $this->buttonOf($html, 'studio-more-options'));
    }

    public function testCategorySelectorsAreRemovedFromStudiosAndChatBar(): void
    {
        // Members select any model directly without passing through categories;
        // neither the studio composer nor the chat chip bar renders workflow tabs or menus.
        $box = $this->twig()->render('snippets/media-composer.twig', $this->pageContext() + [
            'plan' => 'video', 'submit' => 'submit()', 'placeholder' => 'promptPlaceholder()', 'brush' => true,
        ]);
        self::assertStringNotContainsString('data-testid="studio-tools-row"', $box);
        self::assertStringNotContainsString('selectWorkflow(', $box);
        self::assertStringNotContainsString("openParam === 'workflow'", $box);
        self::assertStringNotContainsString("workflow !== 'image.create'", $box);

        $chat = $this->twig()->render('snippets/composer-chips.twig', []);
        self::assertStringNotContainsString('selectWorkflow(', $chat);
        self::assertStringNotContainsString("openParam === 'workflow'", $chat);
        self::assertStringNotContainsString('visibleWorkflowTabs(', $chat);
    }

    private function buttonOf(string $html, string $testId): string
    {
        $start = strpos($html, 'data-testid="' . $testId . '"');
        self::assertNotFalse($start, 'no ' . $testId . ' in the bar');
        $open = strrpos(substr($html, 0, $start), '<button');
        self::assertNotFalse($open);
        $close = strpos($html, '>', $start);
        self::assertNotFalse($close);

        return substr($html, $open, $close - $open + 1);
    }

    /** @return array<string, mixed> */
    private function pageContext(): array
    {
        return [
            'option' => [],
            'services' => [],
            'image' => null,
            'video' => null,
            'templates' => [],
            'template_count' => 0,
            'community_available' => false,
            'community_enabled' => false,
            'user' => ['preferences' => []],
            'workspace' => ['subscription' => null],
        ];
    }

    private function twig(string $layout = ''): Environment
    {
        $root = dirname(__DIR__, 3);
        $twig = new Environment(new ChainLoader([
            // The real layout pulls the whole app shell; this one prints only
            // the block under test.
            new ArrayLoader(['/layouts/main.twig' => $layout]),
            new FilesystemLoader($root . '/resources/views'),
        ]), [
            'debug' => true,
            'strict_variables' => true,
        ]);
        $twig->addFunction(new TwigFunction('__', static fn (string $message): string => $message));
        $twig->addFunction(new TwigFunction('p__', static fn (string $context, string $message): string => $message));

        return $twig;
    }
}
