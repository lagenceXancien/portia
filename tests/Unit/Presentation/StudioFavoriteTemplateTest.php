<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * #451: where the member's star is offered in the Studios' feed. The real feed
 * (with the creation menu it includes) is rendered by Twig, then read as a DOM.
 * The head bar's own star is read in StudioSettingsPaneRemovedTemplateTest; the
 * behaviour behind these controls is in tests/js/studio-favorites.test.js.
 */
final class StudioFavoriteTemplateTest extends TestCase
{
    private const STAR = '//button[@data-testid="creation-favorite"]';

    private const OPTIONS = '//button[@aria-label="Options"]';

    private const FILTER = '//button[@data-testid="creations-favorites-filter"]';

    private const MENU_ENTRY = '//button[@data-testid="creation-menu-favorite"]';

    public function testEachTileCarriesAStarThatSaysItsStateAndDoesNotOpenTheCreation(): void
    {
        $feed = $this->feed();
        $star = $this->single($feed, self::STAR);

        self::assertSame('button', $star->getAttribute('type'));
        self::assertSame('Favorite', $star->getAttribute('aria-label'));
        self::assertSame("item.is_favorite ? 'true' : 'false'", $star->getAttribute(':aria-pressed'));
        // `.stop`: the tile under it opens the creation.
        self::assertSame('toggleFavorite(item)', $star->getAttribute('x-on:click.stop'));
        self::assertFalse($star->hasAttribute('x-on:click'), 'a plain click would reach the tile');
        // Hidden until hovered, but shown to the keyboard and on touch screens, and kept in view once set.
        self::assertSame(
            "item.is_favorite ? null : 'opacity-0 group-hover:opacity-100 focus-visible:opacity-100"
            . " [@media(hover:none)]:opacity-100'",
            $star->getAttribute(':class')
        );
        self::assertNotContains('opacity-0', $this->classes($star));
        // Only what can be starred, and not while it is being generated.
        $this->assertShownOnlyWhen($star, 'canFavorite(item) && !$itemState.inFlight(item.state)');
    }

    public function testTheStarOfATileDoesNotSitOnItsOptionsButton(): void
    {
        $feed = $this->feed();
        $star = $this->single($feed, self::STAR);
        $options = $this->single($feed, self::OPTIONS);

        // Both are placed on the same tile (each behind its own x-if template).
        $tile = $star->parentNode->parentNode;
        self::assertInstanceOf(DOMElement::class, $tile);
        self::assertTrue(
            $tile->isSameNode($options->parentNode->parentNode),
            'the star sits on the tile of « Options »'
        );

        foreach ([$star, $options] as $button) {
            self::assertContains('absolute', $this->classes($button));
            self::assertContains('top-2', $this->classes($button));
        }
        self::assertContains('end-10', $this->classes($star));
        self::assertContains('end-2', $this->classes($options));
        self::assertNotContains('end-2', $this->classes($star));
    }

    public function testTheFeedOffersFavoritesOnlyAsAPressedButton(): void
    {
        $feed = $this->feed();
        $filter = $this->single($feed, self::FILTER);

        self::assertSame('button', $filter->getAttribute('type'));
        self::assertSame('Favorites only', trim($filter->textContent));
        self::assertSame("creationsFavoritesOnly ? 'true' : 'false'", $filter->getAttribute(':aria-pressed'));
        self::assertSame('setCreationsFavoritesOnly(!creationsFavoritesOnly)', $filter->getAttribute('x-on:click'));

        // An empty « Favorites only » says how to fill it, not that nothing was made.
        $empty = $this->single(
            $feed,
            '//template[@x-if="!creationsLoading && creationsLoaded && creations.length === 0"]/p'
        );
        self::assertSame(
            "creationsQuery.trim() ? 'No creations match this search.' : creationsFavoritesOnly"
            . " ? 'Star a creation to find it here.' : 'Your creations will appear here.'",
            $this->unescapeJs($empty->getAttribute('x-text'))
        );
    }

    public function testTheMenuOfACreationStarsAndUnstars(): void
    {
        $feed = $this->feed();
        $entry = $this->single($feed, self::MENU_ENTRY);

        self::assertSame('button', $entry->getAttribute('type'));
        self::assertSame(
            'const target = menu; closeMenu(); toggleFavorite(target)',
            $entry->getAttribute('x-on:click')
        );
        self::assertSame(
            "menu.is_favorite ? 'Remove from favorites' : 'Add to favorites'",
            $this->unescapeJs($this->single($feed, './/span', $entry)->getAttribute('x-text'))
        );
        $this->assertShownOnlyWhen($entry, 'canFavorite(menu)');
    }

    /** The nearest Alpine `x-if` around the element holds exactly this condition. */
    private function assertShownOnlyWhen(DOMElement $element, string $condition): void
    {
        for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->nodeName === 'template' && $node->hasAttribute('x-if')) {
                self::assertSame($condition, $node->getAttribute('x-if'));

                return;
            }
        }

        self::fail('no x-if template holds the element');
    }

    /** The real feed, as Twig renders it (English, app helpers stubbed). */
    private function feed(): DOMXPath
    {
        $twig = new Environment(
            new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'),
            ['autoescape' => 'html']
        );
        $twig->addFunction(new TwigFunction('__', static fn (string $text): string => $text));
        $twig->addFunction(new TwigFunction('p__', static fn (string $context, string $text): string => $text));
        // The feed's other includes call app helpers (asset urls, options, ...) unrelated to the star.
        $twig->registerUndefinedFunctionCallback(
            static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): string => '')
        );
        $twig->registerUndefinedFilterCallback(
            static fn (string $name): TwigFilter => new TwigFilter($name, static fn ($value = null) => $value)
        );

        return $this->dom($twig->render('snippets/creations-feed.twig', []));
    }

    private function dom(string $html): DOMXPath
    {
        // libxml drops attribute names starting with "@": use Alpine's long form.
        $html = (string) preg_replace('/\s@([a-z][\w.:-]*)=/i', ' x-on:$1=', $html);
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function single(DOMXPath $xpath, string $path, ?DOMElement $context = null): DOMElement
    {
        $nodes = $xpath->query($path, $context);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, "exactly one node for $path");
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    /** Twig's `e('js')` writes a space as a   escape: read the expression as the browser does. */
    private function unescapeJs(string $expression): string
    {
        return (string) preg_replace_callback(
            '/\\\\u([0-9a-fA-F]{4})/',
            static fn (array $code): string => mb_chr((int) hexdec($code[1]), 'UTF-8'),
            $expression
        );
    }

    /** @return list<string> */
    private function classes(DOMElement $element): array
    {
        return preg_split('/\s+/', trim($element->getAttribute('class'))) ?: [];
    }
}
