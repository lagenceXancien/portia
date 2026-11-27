<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Recette 02/11: Remix sits next to the studio's title, visible without
 * scrolling, and the action row under the result no longer repeats it.
 *
 * The real studio pages are rendered (layout stubbed), then the Remix button
 * is located by its icon inside each Alpine state block.
 */
final class StudioRemixButtonTemplateTest extends TestCase
{
    private const REMIX = './/button[.//i[contains(concat(" ", normalize-space(@class), " "), " ti-blend-mode ")]]';

    private const IN_FLIGHT = '//template[@x-if="preview && !isProcessing && $itemState.inFlight(preview.state)"]';

    private const TERMINAL = '//template[@x-if="preview && !isProcessing && $itemState.terminal(preview.state)"]';

    public function testActionRowRendersRemixByDefaultAndHidesItOnRequest(): void
    {
        $base = ['new_tooltip' => 'New', 'remix_tooltip' => 'Reuse this'];

        $default = $this->dom($this->twig()->render('snippets/generation-actions.twig', $base));
        $shown = $this->dom($this->twig()->render('snippets/generation-actions.twig', $base + ['remix' => true]));
        $hidden = $this->dom($this->twig()->render('snippets/generation-actions.twig', $base + ['remix' => false]));

        self::assertSame(1, $default->query(self::REMIX)->length);
        self::assertSame(1, $shown->query(self::REMIX)->length);
        self::assertSame(0, $hidden->query(self::REMIX)->length);

        $button = $default->query(self::REMIX)->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertSame('Reuse this', $button->getAttribute('x-tooltip.raw.html'));
        self::assertSame('actionRemix', $button->getAttribute('x-on:click'));
        self::assertStringContainsString('Remix', $button->textContent);
    }

    /** @return array<string,array{string,string}> */
    public static function inFlightStudios(): array
    {
        return [
            'imagine' => ['imagine', 'Generating image...'],
            'video' => ['video', 'Generating video...'],
        ];
    }

    /** @dataProvider inFlightStudios */
    public function testInFlightStudioShowsOneRemixBesideItsTitle(string $studio, string $heading): void
    {
        $xpath = $this->dom($this->renderStudio($studio));
        $block = $this->single($xpath, self::IN_FLIGHT);

        $buttons = $xpath->query(self::REMIX, $block);
        self::assertSame(1, $buttons->length, 'one Remix while generating, not one on top and one below');

        $title = $this->single($xpath, './/h1', $block);
        self::assertSame($heading, trim($title->textContent));

        $button = $buttons->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertTrue($title->parentNode->isSameNode($button->parentNode), 'Remix shares the title row');
        self::assertSame('Reuse this prompt, model and settings', $button->getAttribute('x-tooltip.raw.html'));
        self::assertSame('actionRemix', $button->getAttribute('x-on:click'));
        $this->assertNotHiddenWithin($button, $block);
    }

    /** @return array<string,array{string,string}> */
    public static function terminalStudios(): array
    {
        return [
            'imagine' => ['imagine', self::TERMINAL],
            'video' => ['video', self::TERMINAL],
            'composer' => ['composer', '//template[@x-if="preview && !isProcessing"]'],
        ];
    }

    /** @dataProvider terminalStudios */
    public function testFinishedStudioShowsOneRemixAboveTheResult(string $studio, string $blockPath): void
    {
        $xpath = $this->dom($this->renderStudio($studio));
        $block = $this->single($xpath, $blockPath);

        $buttons = $xpath->query(self::REMIX, $block);
        self::assertSame(1, $buttons->length, 'the action row no longer repeats Remix');

        // The Remix row is the first thing of the result, before any media.
        $content = $this->single($xpath, './*[1]', $block);
        $firstRow = $this->single($xpath, './*[1]', $content);
        self::assertTrue($buttons->item(0)->parentNode->isSameNode($firstRow), 'Remix sits above the result');
        self::assertSame('actionRemix', $buttons->item(0)->getAttribute('x-on:click'));
        self::assertSame(
            'Reuse this prompt, model and settings',
            $buttons->item(0)->getAttribute('x-tooltip.raw.html')
        );
        $this->assertNotHiddenWithin($buttons->item(0), $block);

        // The action row (New) is still rendered, just without Remix.
        $new = $xpath->query('.//button[.//i[contains(@class, "ti-square-rounded-plus")]]', $block);
        self::assertSame(1, $new->length);
    }

    /**
     * Nothing between the state block and the button hides it: no "hidden"
     * class, no x-show/x-cloak, no nested x-if template.
     */
    private function assertNotHiddenWithin(DOMElement $button, DOMElement $block): void
    {
        for ($node = $button; $node instanceof DOMElement && !$node->isSameNode($block); $node = $node->parentNode) {
            $classes = preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [];
            self::assertNotContains('hidden', $classes, 'Remix is not hidden by a class');
            self::assertNotContains('invisible', $classes, 'Remix is not hidden by a class');
            self::assertFalse($node->hasAttribute('x-show'), 'Remix is not toggled off by x-show');
            self::assertFalse($node->hasAttribute('x-cloak'), 'Remix is not cloaked');
            self::assertNotSame('template', $node->nodeName, 'Remix is not behind another x-if');
        }
    }

    private function renderStudio(string $studio): string
    {
        return $this->twig()->render("templates/app/$studio.twig", []);
    }

    private function twig(): Environment
    {
        $shell = '{% block template %}{% endblock %}';
        $loader = new ChainLoader([
            new ArrayLoader(['layouts/main.twig' => $shell, '/layouts/main.twig' => $shell]),
            new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'),
        ]);
        $twig = new Environment($loader, ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('__', static fn (string $text): string => $text));
        $twig->addFunction(new TwigFunction('p__', static fn (string $context, string $text): string => $text));
        // Studio pages call app helpers (asset urls, options, ...) unrelated to Remix.
        $twig->registerUndefinedFunctionCallback(
            static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): string => '')
        );
        $twig->registerUndefinedFilterCallback(
            static fn (string $name): TwigFilter => new TwigFilter($name, static fn ($value = null) => $value)
        );

        return $twig;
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
}
