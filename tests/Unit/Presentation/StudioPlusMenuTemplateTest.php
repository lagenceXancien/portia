<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * #648: the Studios' bar has one « + », a menu in two sections, after the
 * Chat's own « + »: « Add » (the reference zones) and « For this creation »
 * (project, project style, style). The folder chip, the project-style
 * switch and the Style chip leave the row. The real Twig is rendered.
 */
final class StudioPlusMenuTemplateTest extends TestCase
{
    public function testTheImageBarHasOnePlusWithBothSectionsAndNoProjectOrStyleChip(): void
    {
        $html = $this->renderComposer('imagine', ['attachments' => true, 'project' => true, 'styles' => true, 'brush' => true]);

        self::assertSame(1, substr_count($html, 'data-testid="studio-plus-button"'));
        $menu = $this->menu($html);
        self::assertStringContainsString('>Add<', $menu);
        self::assertStringContainsString('>For this creation<', $menu);
        self::assertStringContainsString('x-for="action in plusAddActions()"', $menu);
        self::assertStringContainsString('@click="openReferencePicker(action.slot)"', $menu);
        // The row's state goes through the JS escaper: its words stay, its spaces do not.
        self::assertMatchesRegularExpression('/From.{1,8}the.{1,8}library.{1,8}or.{1,8}your.{1,8}device/', $menu);
        self::assertStringContainsString('data-testid="studio-plus-project"', $menu);
        self::assertStringContainsString('data-testid="studio-plus-project-style"', $menu);
        self::assertStringContainsString('data-testid="studio-plus-style"', $menu);
        self::assertStringContainsString("openStyles('styles')", $menu);
        self::assertStringContainsString('$store.studioProject.open()', $menu);

        // Gone from the row: the folder, the project-style switch, the Style chip.
        self::assertStringNotContainsString('data-testid="studio-project-open"', $html);
        self::assertStringNotContainsString('data-testid="studio-project-chip"', $html);
        self::assertStringNotContainsString('data-testid="studio-style-chip"', $html);
        self::assertStringNotContainsString("openParam === 'style'", $html);
        // The pile and the file fields stay.
        self::assertStringContainsString('reference-input-${slot.key}', $html);
        self::assertStringContainsString('attachmentsExpanded = true', $html);

        // The row wraps from sm up and scrolls on a phone (main, #439); the long labels end in an ellipsis.
        self::assertMatchesRegularExpression('/<div class="flex flex-wrap gap-1 items-center min-w-0 grow max-sm:flex-nowrap max-sm:overflow-x-auto max-sm:\[scrollbar-width:none\] max-sm:\[&>\*\]:shrink-0"/', $html);
        // The « › » at the phone row's edge follows a model, a value or a reference changed by code, not only a scroll or a click.
        self::assertStringContainsString('x-effect="void [adapter?.model?.key, quickParamsList, JSON.stringify(params), referenceItems?.()?.length]; $nextTick(() => look())"', $html);
        self::assertStringContainsString('class="truncate max-w-[10rem]" x-text="adapterDisplayName()"', $html);
        // The chip shows the short value, its tooltip the full wording; the text and the icons are small.
        self::assertStringContainsString('class="truncate max-w-[7rem]" x-text="paramChipLabel(f)" :title="paramLabel(f)"', $html);
        self::assertStringContainsString("h-8 text-xs rounded-xl", $html);
        self::assertStringNotContainsString('<i class="text-xl ti" :class="paramIcon(f.key)"></i>', $html);
        // The cost rides on the send button's tooltip with the credits left; in the row only when the credits fall short.
        self::assertStringContainsString('data-testid="studio-cost-shortfall"', $html);
        // Twig escapes the attribute; the browser reads it back as `estimation > 0 && creditShortfall()`.
        self::assertStringContainsString('<template x-if="adapter.model.estimation &amp;&amp; adapter.model.estimation &gt; 0 && creditShortfall()">', $html);
        self::assertMatchesRegularExpression('/data-testid="studio-send"/', $html);
        // Both sentences go through the JS escaper: their words stay, their spaces do not.
        self::assertMatchesRegularExpression('/Estimated.{1,8}cost.{1,16}about.{1,16}count.{1,8}credits/', $html);
        self::assertMatchesRegularExpression('/count.{1,16}credits.{1,8}left/', $html);
        self::assertStringNotContainsString('Minimum credits required to use this model', $html);
        self::assertStringContainsString("'contents [&>*]:shrink-0'", (string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/snippets/composer-chips.twig'));
    }

    public function testTheVideoBarNamesTheVideoStyleOfTheProject(): void
    {
        $menu = $this->menu($this->renderComposer('video', ['attachments' => true, 'project' => true, 'styles' => true, 'cinema' => true]));

        // The sentence goes through the JS escaper: its words stay, its spaces do not.
        self::assertMatchesRegularExpression('/Colours.{1,8}and.{1,8}tone/', $menu);
        self::assertStringNotContainsString('Logo', $menu);
    }

    public function testTheMusicBarGetsThePlusWithForThisCreationOnly(): void
    {
        $html = $this->renderComposer('composer', ['project' => true]);

        self::assertSame(1, substr_count($html, 'data-testid="studio-plus-button"'));
        $menu = $this->menu($html);
        self::assertStringContainsString('>For this creation<', $menu);
        self::assertStringContainsString('x-show="true || false"', $menu);
        self::assertStringContainsString('data-testid="studio-plus-project"', $menu);
        // No zone, no project style, no rendering style in Music.
        self::assertStringNotContainsString('data-testid="studio-plus-project-style"', $menu);
        self::assertStringNotContainsString('data-testid="studio-plus-style"', $menu);
        self::assertStringNotContainsString('reference-input-', $html);
    }

    public function testAHostedBarWithoutAProjectGetsTheZonesAndTheStyleWithItsPrefix(): void
    {
        $html = $this->renderComposer('imagine', ['attachments' => true, 'styles' => true, 'studio_modal_prefix' => 'tl-studio-']);

        $menu = $this->menu($html);
        self::assertStringContainsString('>Add<', $menu);
        self::assertStringNotContainsString('data-testid="studio-plus-project"', $menu);
        self::assertStringContainsString('data-testid="studio-plus-style"', $menu);
        self::assertStringContainsString("openStyles('tl-studio-styles')", $menu);
        self::assertStringContainsString("modal.open('tl-studio-options')", $menu);
        // No project here: the « For this creation » heading shows only where styles are on.
        self::assertStringContainsString('x-show="false || stylesEnabled()"', $menu);
        self::assertStringNotContainsString("openParam === 'style'", $html, 'no second Style chip beside the « + »');
    }

    public function testThePickerWindowHasItsTwoTabsWhereTheStudiosAskForThem(): void
    {
        $withTabs = $this->twig()->render('snippets/media-library-picker-modal.twig', ['picker_upload' => true]);
        self::assertStringContainsString('data-testid="reference-picker-tabs"', $withTabs);
        self::assertStringContainsString('data-testid="reference-picker-tab-library"', $withTabs);
        self::assertStringContainsString('data-testid="reference-picker-tab-upload"', $withTabs);
        self::assertStringContainsString('@click="choosePickerFiles()"', $withTabs);
        self::assertStringContainsString('@drop.prevent="dropOnPicker($event)"', $withTabs);
        // Both tabs share one body of a fixed height, the submit row inside it: no jump between them.
        self::assertStringContainsString('data-testid="reference-picker-body"', $withTabs);
        self::assertGreaterThan(strpos($withTabs, 'data-testid="reference-picker-body"'), strpos($withTabs, 'type="submit"'));
        self::assertStringNotContainsString('data-testid="reference-picker-body"', $this->twig()->render('snippets/media-library-picker-modal.twig', []));
        self::assertMatchesRegularExpression('/data-testid="reference-picker-tab-library">\s*<i[^>]*><\/i>\s*Library\s*<\/button>/', $withTabs);
        self::assertMatchesRegularExpression('/data-testid="reference-picker-tab-upload">\s*<i[^>]*><\/i>\s*Upload\s*<\/button>/', $withTabs);

        // The Chat's and the editor's windows keep their single list.
        $plain = $this->twig()->render('snippets/media-library-picker-modal.twig', []);
        self::assertStringNotContainsString('reference-picker-tabs', $plain);
        self::assertStringNotContainsString('dropOnPicker', $plain);

        // The Studios' pages and the timeline's hosted boxes ask for the tabs.
        $root = dirname(__DIR__, 3) . '/resources/views/';
        foreach (['templates/app/imagine.twig', 'templates/app/video.twig', 'snippets/timeline/panel-film.twig'] as $page) {
            self::assertStringContainsString('media-library-picker-modal.twig" with {picker_upload: true}', (string) file_get_contents($root . $page), $page);
        }
    }

    public function testTheChipsKeepTheirStyleChipWhereNoPlusCarriesIt(): void
    {
        $context = $this->context('imagine') + ['styles' => true];

        $alone = $this->twig()->render('snippets/composer-chips.twig', $context);
        self::assertStringContainsString("openParam === 'style'", $alone, 'the chat island keeps its Style chip');

        $withPlus = $this->twig()->render('snippets/composer-chips.twig', $context + ['styles_in_plus' => true]);
        self::assertStringNotContainsString("openParam === 'style'", $withPlus);
    }

    public function testThePlusIsAMenuButtonThatKeepsTheNudge(): void
    {
        $html = $this->renderComposer('imagine', ['attachments' => true, 'project' => true, 'styles' => true]);
        $start = strpos($html, 'data-testid="studio-plus-button"');
        self::assertNotFalse($start);
        $open = strrpos(substr($html, 0, $start), '<button');
        $button = substr($html, (int) $open, strpos($html, '</button>', $start) - (int) $open);

        self::assertStringContainsString('@click="addReference()"', $button);
        self::assertStringContainsString('aria-haspopup="menu"', $button);
        self::assertStringContainsString('reference-nudge', $button);
        self::assertStringContainsString('ti-plus', $button);
    }

    /** The menu's markup, from its root to the « + » button. */
    private function menu(string $html): string
    {
        $start = strpos($html, 'data-testid="studio-plus-menu"');
        $end = strpos($html, 'data-testid="studio-plus-button"');
        self::assertNotFalse($start, 'no « + » menu');
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /** @param array<string,mixed> $extra */
    private function renderComposer(string $plan, array $extra = []): string
    {
        return $this->twig()->render('snippets/media-composer.twig', $this->context($plan) + $extra);
    }

    /** @return array<string,mixed> */
    private function context(string $plan): array
    {
        return [
            'plan' => $plan,
            'submit' => 'submit()',
            'placeholder' => 'promptPlaceholder()',
            'option' => [
                'features' => ['prompt_composer' => ['surprise_enabled' => true, 'enhance_enabled' => true]],
                'billing' => ['usage_mode' => 'unpaced'],
            ],
            'workspace' => ['subscription' => ['plan' => ['config' => [$plan => ['is_enabled' => true]]]]],
        ];
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'));
        $twig->addFunction(new TwigFunction('__', static fn (string $m): string => $m));
        $twig->addFunction(new TwigFunction('p__', static fn (string $c, string $m): string => $m));

        return $twig;
    }
}
