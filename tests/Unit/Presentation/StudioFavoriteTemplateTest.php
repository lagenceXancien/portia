<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

/**
 * #451: where the member's star is offered in the Studios' feed. The head bar's
 * own star is read in StudioSettingsPaneRemovedTemplateTest; the behaviour
 * behind these controls is in tests/js/studio-favorites.test.js.
 */
final class StudioFavoriteTemplateTest extends TestCase
{
    public function testEachTileCarriesAStarThatSaysItsStateAndDoesNotOpenTheCreation(): void
    {
        $star = $this->tag('snippets/creations-feed.twig', 'data-testid="creation-favorite"');

        self::assertStringStartsWith('<button type="button"', $star);
        self::assertStringContainsString('aria-label="{{ p__(\'label\', \'Favorite\') }}"', $star);
        self::assertStringContainsString(':aria-pressed="item.is_favorite ? \'true\' : \'false\'"', $star);
        // `.stop`: the tile under it opens the creation.
        self::assertStringContainsString('@click.stop="toggleFavorite(item)"', $star);
        // Hidden until hovered, but shown to the keyboard, and kept in view once set.
        self::assertStringContainsString('focus-visible:opacity-100', $star);
        self::assertStringContainsString('item.is_favorite ? null :', $star);
    }

    public function testTheStarOfATileDoesNotSitOnItsOptionsButton(): void
    {
        $feed = $this->source('snippets/creations-feed.twig');
        $star = $this->tag('snippets/creations-feed.twig', 'data-testid="creation-favorite"');
        $options = $this->tag('snippets/creations-feed.twig', 'aria-label="{{ p__(\'label\', \'Options\') }}"');

        self::assertStringContainsString('absolute top-2 end-10 ', $star);
        self::assertStringContainsString('absolute top-2 end-2 ', $options);
        // Only what can be starred, and not while it is being generated.
        self::assertStringContainsString(
            '<template x-if="canFavorite(item) && !$itemState.inFlight(item.state)">',
            substr($feed, 0, (int) strpos($feed, $star))
        );
    }

    public function testTheFeedOffersFavoritesOnlyAsAPressedButton(): void
    {
        $filter = $this->tag('snippets/creations-feed.twig', 'data-testid="creations-favorites-filter"');

        self::assertStringStartsWith('<button type="button"', $filter);
        self::assertStringContainsString(':aria-pressed="creationsFavoritesOnly ? \'true\' : \'false\'"', $filter);
        self::assertStringContainsString('@click="setCreationsFavoritesOnly(!creationsFavoritesOnly)"', $filter);
        self::assertStringContainsString(
            "creationsFavoritesOnly ? '{{ __('Star a creation to find it here.')|e('js') }}'",
            $this->source('snippets/creations-feed.twig')
        );
    }

    public function testTheMenuOfACreationStarsAndUnstars(): void
    {
        $menu = $this->source('snippets/creation-menu.twig');
        $entry = $this->tag('snippets/creation-menu.twig', 'data-testid="creation-menu-favorite"');

        self::assertStringContainsString('toggleFavorite(target)', $entry);
        self::assertStringContainsString('<template x-if="canFavorite(menu)">', $menu);
        self::assertStringContainsString("p__('button', 'Remove from favorites')", $menu);
        self::assertStringContainsString("p__('button', 'Add to favorites')", $menu);
    }

    /** The opening tag that holds this attribute. */
    private function tag(string $template, string $attribute): string
    {
        $source = $this->source($template);
        $at = strpos($source, $attribute);
        self::assertNotFalse($at, $template . ' has no ' . $attribute);
        $start = (int) strrpos(substr($source, 0, (int) $at), '<');
        // An Alpine arrow or comparison may hold a « > »: the tag ends at the first one outside quotes.
        $quoted = false;
        for ($i = $start, $length = strlen($source); $i < $length; $i++) {
            if ($source[$i] === '"') {
                $quoted = !$quoted;
            } elseif ($source[$i] === '>' && !$quoted) {
                return substr($source, $start, $i - $start + 1);
            }
        }

        self::fail($template . ': the tag holding ' . $attribute . ' is not closed.');
    }

    private function source(string $template): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/' . $template
        ));
    }
}
