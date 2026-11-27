<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * #652: on a Studio page the pickers, the count and « More options » give
 * way to one summary chip and a panel anchored on the bar that holds every
 * setting; the page has no options window any more. A hosted box keeps the
 * chips and its window. The real Twig is rendered.
 */
final class StudioSettingsPanelTemplateTest extends TestCase
{
    public function testTheStudioBarHasTheSummaryChipAndThePanelInPlaceOfThePickers(): void
    {
        $html = $this->renderComposer('video', ['attachments' => true, 'project' => true, 'styles' => true, 'cinema' => true, 'settings_panel' => true]);

        self::assertSame(1, substr_count($html, 'data-testid="studio-settings-chip"'));
        self::assertSame(1, substr_count($html, 'data-testid="studio-settings-panel"'));
        self::assertStringContainsString('x-for="part in settingsSummary()"', $html);
        // Plain text: the chosen values, « Options » while there is none, no frame and no icon on the chip.
        self::assertStringContainsString('<span x-show="!settingsSummary().length" data-settings-empty>Options</span>', $html);
        self::assertStringNotContainsString('ti-adjustments-horizontal', $html);
        self::assertMatchesRegularExpression('/<button type="button" class="flex relative gap-2 items-center px-1\.5 h-8 [^"]*text-content-dimmed[^"]*"[^>]*data-testid="studio-settings-chip"/', $html);
        self::assertDoesNotMatchRegularExpression('/<button type="button" class="[^"]*border[^"]*"[^>]*data-testid="studio-settings-chip"/', $html);
        self::assertStringContainsString(':aria-label="settingsSummaryLabel()"', $html);
        self::assertStringContainsString('data-testid="studio-settings-dot"', $html);
        // The panel holds the fields list, the model row left out, the zones and the cinema in.
        self::assertStringContainsString('x-for="f in paramsList"', $html);
        self::assertStringContainsString('x-for="slot in referenceSlots()"', $html);
        self::assertStringContainsString('cinema-panel', $html);
        self::assertStringNotContainsString('class="font-bold" x-text="adapterDisplayName()"', $html, 'no model row inside the panel');
        // Gone from the row: the pickers, the count, « More options ».
        self::assertStringNotContainsString('x-for="f in quickParamsList"', $html);
        self::assertStringNotContainsString('aria-label="Number of times"', $html);
        self::assertStringNotContainsString('data-testid="studio-more-options"', $html);
        // A click outside closes it unless it lands in a window; Escape closes it; the cinema row opens it.
        self::assertStringContainsString('@click.outside="settingsPanelOutside($event)"', $html);
        self::assertStringContainsString('@click="openStudioSettings()"', $html);
        // Nothing on the page opens the window any more.
        self::assertStringNotContainsString("modal.open('options')", $html);
        // The chip and the panel stay whatever template is chosen: outside the template's x-if.
        $chip = strpos($html, 'data-testid="studio-settings"');
        $templateIf = strpos($html, '<template x-if="!selectedTemplate">');
        self::assertNotFalse($chip);
        self::assertTrue($templateIf === false || $chip < $templateIf, 'the settings chip sits before any !selectedTemplate block');
        // Focus: Escape asks the handler that leaves a window in front alone; the cross and the chip carry refs.
        self::assertStringContainsString('@keydown.escape.window="settingsPanelEscape()"', $html);
        self::assertStringContainsString('x-ref="settingsClose"', $html);
        self::assertStringContainsString('x-ref="settingsChip"', $html);
    }

    public function testThePanelAloneCarriesTheZonesAndIsAnchored(): void
    {
        $panel = $this->twig()->render('snippets/studio-settings-panel.twig', ['references' => true, 'cinema' => false]);

        self::assertStringContainsString('x-for="slot in referenceSlots()"', $panel);
        self::assertMatchesRegularExpression('/<div class="menu [^"]*" x-anchored [^>]*role="dialog" aria-label="Options" data-testid="studio-settings-panel">/', $panel);
        self::assertStringContainsString('aria-haspopup="dialog"', $panel);
        self::assertStringContainsString('data-testid="studio-settings-close"', $panel);

        $noZones = $this->twig()->render('snippets/studio-settings-panel.twig', ['references' => false, 'cinema' => false]);
        self::assertStringNotContainsString('x-for="slot in referenceSlots()"', $noZones);
    }

    public function testTheMusicBarHasThePanelToo(): void
    {
        $html = $this->renderComposer('composer', ['project' => true, 'settings_panel' => true]);

        self::assertSame(1, substr_count($html, 'data-testid="studio-settings-chip"'));
        self::assertStringNotContainsString('x-for="slot in referenceSlots()"', $html, 'no zones in Music');
        self::assertStringNotContainsString('cinema-panel', $html);
    }

    public function testAHostedBarKeepsItsChipsAndItsWindow(): void
    {
        $html = $this->renderComposer('imagine', ['attachments' => true, 'styles' => true, 'studio_modal_prefix' => 'tl-studio-']);

        self::assertStringNotContainsString('data-testid="studio-settings-chip"', $html);
        self::assertStringContainsString('x-for="f in quickParamsList"', $html);
        self::assertStringContainsString('data-testid="studio-more-options"', $html);
        self::assertStringContainsString("modal.open('tl-studio-options')", $html);
    }

    public function testTheStudioPagesAskForThePanelAndDropTheWindow(): void
    {
        $root = dirname(__DIR__, 3) . '/resources/views/';
        foreach (['imagine', 'video', 'composer'] as $page) {
            $source = (string) file_get_contents($root . 'templates/app/' . $page . '.twig');
            self::assertStringContainsString('settings_panel: true', $source, $page);
            self::assertStringNotContainsString('studio-options-modal.twig', $source, $page . ' still has the window');
        }
        // The hosts keep theirs.
        foreach (['snippets/timeline/panel-film.twig', 'snippets/chat/studio-island.twig'] as $host) {
            self::assertStringContainsString('studio-options-modal.twig', (string) file_get_contents($root . $host), $host);
        }
    }

    public function testThePlusMenuFullRowOpensThePanelOnAStudioPage(): void
    {
        $withPanel = $this->twig()->render('snippets/studio-plus-menu.twig', ['project' => true, 'plan' => 'imagine', 'settings_panel' => true]);
        self::assertStringContainsString('@click="referenceMenuOpen = false; openStudioSettings()"', $withPanel);
        self::assertStringNotContainsString("modal.open('options')", $withPanel);

        $hosted = $this->twig()->render('snippets/studio-plus-menu.twig', ['plan' => 'imagine', 'studio_modal_prefix' => 'tl-studio-']);
        self::assertStringContainsString("@click=\"referenceMenuOpen = false; modal.open('tl-studio-options')\"", $hosted);
        self::assertStringNotContainsString('openStudioSettings', $hosted);
    }

    /** @param array<string,mixed> $extra */
    private function renderComposer(string $plan, array $extra = []): string
    {
        return $this->twig()->render('snippets/media-composer.twig', [
            'plan' => $plan,
            'submit' => 'submit()',
            'placeholder' => 'promptPlaceholder()',
            'option' => [
                'features' => ['prompt_composer' => ['surprise_enabled' => true, 'enhance_enabled' => true]],
                'billing' => ['usage_mode' => 'unpaced'],
            ],
            'workspace' => ['subscription' => ['plan' => ['config' => [$plan => ['is_enabled' => true]]]]],
        ] + $extra);
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'));
        $twig->addFunction(new TwigFunction('__', static fn (string $m): string => $m));
        $twig->addFunction(new TwigFunction('p__', static fn (string $c, string $m): string => $m));

        return $twig;
    }
}
