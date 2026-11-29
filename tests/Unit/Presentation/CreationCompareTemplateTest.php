<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DOMDocument;
use DOMXPath;
use Gettext\Loader\StrictPoLoader;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * #451 Compare: the double view is a labelled modal dialog, each side a named group, the keys are read
 * on the window while it is open, every text goes through the translator, and the Studios' feed carries
 * the three snippets (the pick on a tile, the row's action, the bar and the view).
 */
final class CreationCompareTemplateTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../resources/views';

    public function testDoubleViewIsAnAccessibleModalDialogWithTwoNamedSides(): void
    {
        $html = $this->render('snippets/creation-compare.twig');
        $xpath = $this->dom($html);

        $dialog = $xpath->query('//div[@role="dialog"]');
        self::assertSame(1, $dialog->length);
        $element = $dialog->item(0);
        self::assertSame('true', $element->getAttribute('aria-modal'));
        // Focusable by script, so focus can stay on the dialog while Tab changes the side.
        self::assertSame('-1', $element->getAttribute('tabindex'));
        self::assertSame('creation-compare', $element->getAttribute('data-testid'));

        $title = $xpath->query('//*[@id="' . $element->getAttribute('aria-labelledby') . '"]');
        self::assertSame(1, $title->length, 'the dialog is named by its heading');
        self::assertSame(self::t('Compare', 'heading'), trim($title->item(0)->textContent));

        $sides = $xpath->query('//section[@role="group"]');
        self::assertSame(1, $sides->length, 'one section, repeated for each side by x-for');
        self::assertStringContainsString(self::t('Left creation'), $html);
        self::assertStringContainsString(self::t('Right creation'), $html);
        self::assertStringContainsString('aria-current', $html);

        // The keys are read on the window, before the page's own arrows.
        self::assertStringContainsString('@keydown.window.capture="$store.creationCompare.onKey($event)"', $html);

        self::assertNotEmpty($this->labelled($xpath, self::t('Close the comparison', 'button')));
        self::assertNotEmpty($this->labelled($xpath, self::t('Clear the comparison', 'button')));
    }

    public function testEveryTextGoesThroughTheTranslator(): void
    {
        $text = trim((string) preg_replace('/<[^>]*>/', ' ', $this->render('snippets/creation-compare.twig')));

        self::assertStringContainsString(self::t('Compare', 'button'), $text);
        self::assertStringContainsString(self::t('Previous', 'button'), $text);
        self::assertStringContainsString(self::t('Next', 'button'), $text);
        self::assertStringContainsString(self::t('← → move both sides, Tab changes the active side, Escape closes.'), $text);

        // The texts written by Alpine sit in attributes.
        $html = $this->render('snippets/creation-compare.twig');
        self::assertStringContainsString(self::t(':position of :total'), $html);
        self::assertStringContainsString(self::t('1 creation picked to compare'), $html);
        self::assertStringContainsString(self::t('2 creations picked to compare'), $html);
    }

    public function testPickIsAToggleButtonNamedForScreenReaders(): void
    {
        $html = $this->render('snippets/creation-compare-pick.twig', ['item' => 'item', 'ready' => 'item.object === \'image\'']);
        $xpath = $this->dom($html);

        $button = $xpath->query('//button[@aria-label]');
        self::assertSame(1, $button->length);
        self::assertSame(self::t('Pick to compare'), $button->item(0)->getAttribute('aria-label'));
        self::assertStringContainsString('$store.creationCompare.toggle(item)', $html);
        // A toggle button, not a checkbox: the montage pick on the same tile is the tile's one checkbox.
        self::assertStringContainsString(':aria-pressed=', $html);
        self::assertStringNotContainsString('role="checkbox"', $html);
    }

    public function testPickIsReachableByKeyboardAndTouch(): void
    {
        $html = $this->render('snippets/creation-compare-pick.twig', ['item' => 'item', 'ready' => 'true']);
        $button = $this->dom($html)->query('//button[@aria-label]')->item(0);
        $classes = preg_split('/\s+/', trim($button->getAttribute('class')));

        // `hidden` took the button out of the tab order; opacity keeps it in, and shows it on focus or without hover.
        self::assertNotContains('hidden', $classes);
        self::assertContains('opacity-0', $classes);
        foreach (['group-hover:opacity-100', 'group-focus-within:opacity-100', 'focus-visible:opacity-100', '[@media(hover:none)]:opacity-100'] as $shown) {
            self::assertContains($shown, $classes);
        }
        self::assertNull($button->attributes->getNamedItem('tabindex'));
    }

    public function testRowActionAsksTheStoreWhetherTwoTakesAreReady(): void
    {
        $html = $this->render('snippets/creation-compare-row.twig');

        self::assertStringContainsString('$store.creationCompare.rowReady(', $html);
        self::assertStringContainsString('$store.creationCompare.compareRow(', $html);
        self::assertStringContainsString('$event.currentTarget', $html);
        self::assertStringContainsString(self::t('Compare', 'button'), $html);
    }

    public function testPicksBarFollowsTheFeedAndClosesTheViewWithIt(): void
    {
        $html = $this->render('snippets/creation-compare.twig');

        // A deleted creation, a changed filter and a feed torn down all reach the store.
        self::assertStringContainsString('data-creation-compare-bar', $html);
        self::assertStringContainsString('@library-item-deleted.window="$store.creationCompare.forget($event.detail.id)"', $html);
        self::assertStringContainsString('$store.creationCompare.reconcile(creations)', $html);
        self::assertStringContainsString('destroy() { $store.creationCompare.close() }', $html);
        self::assertStringContainsString('$store.creationCompare.compare(creations, $event.currentTarget)', $html);
    }

    public function testViewDoesNotRepeatThePromptAsPictureNameAndAnnouncesTheSide(): void
    {
        $xpath = $this->dom($this->render('snippets/creation-compare.twig'));

        $image = $xpath->query('//img[@class]')->item(0);
        self::assertStringContainsString("params?.prompt ? ''", $image->getAttribute(':alt'));

        $live = $xpath->query('//*[@data-testid="creation-compare-announcement"]')->item(0);
        self::assertSame('polite', $live->getAttribute('aria-live'));
        self::assertSame('$store.creationCompare.announcement', $live->getAttribute('x-text'));
    }

    public function testThePickSitsAwayFromTheMontagePickInTheFeedSource(): void
    {
        $feed = (string) file_get_contents(self::ROOT . '/snippets/creations-feed.twig');

        // Not next to the montage pick: the favourite star of #668 goes there, and adjacent edits conflict.
        self::assertDoesNotMatchRegularExpression('~montage-pick\.twig[^\n]*\n\s*\{% include "snippets/creation-compare-pick~', $feed);
        self::assertGreaterThan(
            (int) strpos($feed, 'snippets/montage-pick.twig'),
            (int) strpos($feed, 'snippets/creation-compare-pick.twig')
        );
    }

    public function testTheRenderedFeedCarriesTheBarTheViewTheRowActionAndThePick(): void
    {
        $twig = new Environment(new FilesystemLoader(self::ROOT), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('__', static fn (string $text): string => self::t($text)));
        $twig->addFunction(new TwigFunction('p__', static fn (string $context, string $text): string => self::t($text, $context)));
        // The feed's other snippets call helpers this test does not care about.
        $twig->registerUndefinedFunctionCallback(static fn (string $name) => new TwigFunction($name, static fn () => null));
        $twig->registerUndefinedFilterCallback(static fn (string $name) => new TwigFilter($name, static fn ($value) => $value));

        $html = $twig->render('snippets/creations-feed.twig', ['gutter' => '']);

        self::assertSame(1, substr_count($html, 'data-testid="creation-compare"'), 'one double view in the feed');
        self::assertStringContainsString('$store.creationCompare.compare(creations, $event.currentTarget)', $html);
        self::assertSame(1, substr_count($html, 'data-creation-compare-bar'), 'one picks bar in the feed');
        // The row action offers itself on finished takes only, and passes where it was clicked.
        self::assertStringContainsString('$store.creationCompare.rowReady(row.items.filter(item => $itemState.success(item.state)))', $html);
        self::assertStringContainsString('$store.creationCompare.compareRow(row.items.filter(item => $itemState.success(item.state)), $event.currentTarget)', $html);
        self::assertStringContainsString('aria-label="' . self::t('Pick to compare') . '"', $html);
        // The pick comes after the tile's options button, away from the montage pick.
        self::assertGreaterThan(
            (int) strpos($html, 'aria-label="' . self::t('Options', 'label') . '"'),
            (int) strpos($html, 'aria-label="' . self::t('Pick to compare') . '"')
        );
        self::assertStringContainsString('$store.creationCompare.toggle(item)', $html);
        // The pick is offered on a finished image only.
        self::assertStringContainsString('x-if="item.object === &#039;image&#039; &amp;&amp; item.output_file &amp;&amp; $itemState.success(item.state)"', $html);
    }

    /** @dataProvider frenchTexts */
    public function testEveryNewTextHasAFrenchTranslation(?string $context, string $text): void
    {
        $catalog = (new StrictPoLoader())->loadFile(self::ROOT . '/../../locale/fr-FR/LC_MESSAGES/messages.po');
        $translation = $catalog->find($context, $text);

        self::assertNotNull($translation, $text . ' is missing from the French catalogue');
        self::assertNotSame('', (string) $translation->getTranslation(), $text . ' has no French text');
        self::assertNotSame($text, (string) $translation->getTranslation(), $text . ' is not translated');
    }

    /** @return iterable<array{?string, string}> */
    public static function frenchTexts(): iterable
    {
        yield [null, '1 creation picked to compare'];
        yield [null, '2 creations picked to compare'];
        yield ['button', 'Compare'];
        yield ['heading', 'Compare'];
        yield ['button', 'Clear the comparison'];
        yield ['button', 'Close the comparison'];
        yield [null, '← → move both sides, Tab changes the active side, Escape closes.'];
        yield [null, 'Left creation'];
        yield [null, 'Right creation'];
        yield [null, ':position of :total'];
        yield ['button', 'Previous'];
        yield ['button', 'Next'];
        yield [null, 'Pick to compare'];
        yield [null, 'Pick two creations of the same type to compare them.'];
        yield [null, 'Only images can be compared for now.'];
        yield [null, 'Active side: :side'];
    }

    /** What the stand-in translator makes of a text: a mark that survives HTML and JS escaping. */
    private static function t(string $text, string $context = ''): string
    {
        return 'T' . substr(md5($context . "" . $text), 0, 8);
    }

    /** @param array<string,mixed> $context */
    private function render(string $template, array $context = []): string
    {
        $twig = new Environment(new FilesystemLoader(self::ROOT), ['autoescape' => 'html', 'strict_variables' => true]);
        // The translator is marked, so a text that skips it shows.
        $twig->addFunction(new TwigFunction('__', static fn (string $text): string => self::t($text)));
        $twig->addFunction(new TwigFunction('p__', static fn (string $context, string $text): string => self::t($text, $context)));

        return $twig->render($template, $context);
    }

    private function dom(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        // A teleported template keeps its content as children here, which is what we want to inspect.
        $dom->loadHTML('<?xml encoding="utf-8"?><body>' . str_replace(['<template', '</template>'], ['<div data-template', '</div>'], $html) . '</body>');
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    /** @return list<string> */
    private function labelled(DOMXPath $xpath, string $label): array
    {
        $found = [];
        foreach ($xpath->query('//button[@aria-label]') as $button) {
            if ($button->getAttribute('aria-label') === $label) {
                $found[] = $label;
            }
        }

        return $found;
    }
}
