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
 * #449, recette 10/11 feedback 13: a finished video is downloaded from a
 * visible button that follows the route naming the file, and the player no
 * longer offers its own download (which saved the stored file under its
 * identifier).
 */
final class VideoDownloadButtonTemplateTest extends TestCase
{
    private const TERMINAL = '//template[@x-if="preview && !isProcessing && $itemState.terminal(preview.state)"]';

    public function testTheFinishedVideoHasAVisibleDownloadThroughItsRoute(): void
    {
        $xpath = $this->dom($this->render('templates/app/video.twig'));
        $block = $this->single($xpath, self::TERMINAL);

        $link = $this->single($xpath, './/a[@data-testid="creation-download"]', $block);
        self::assertSame('$mediaDownload.href(preview.output_file)', $link->getAttribute(':href'));
        self::assertSame("\$mediaDownload.name(preview.output_file, 'video.mp4')", $link->getAttribute(':download'));
        self::assertStringContainsString('Download', $link->textContent);
        self::assertSame(1, $xpath->query('.//i[contains(@class, "ti-download")]', $link)->length);

        // Shown once the video is there, in the row above the result.
        $guard = $link->parentNode;
        self::assertInstanceOf(DOMElement::class, $guard);
        self::assertSame('template', $guard->nodeName);
        self::assertSame('$itemState.success(preview.state) && preview.output_file', $guard->getAttribute('x-if'));
        $row = $this->single($xpath, './*[1]/*[1]', $block);
        self::assertTrue($guard->parentNode->isSameNode($row), 'the download sits in the first row, above the result');
    }

    public function testThePlayerOffersNoDownloadOfItsOwn(): void
    {
        $xpath = $this->dom($this->render('templates/app/video.twig'));

        $player = $this->single($xpath, '//video[@data-creation-player]');
        self::assertSame('nodownload', $player->getAttribute('controlslist'));
    }

    private function render(string $template): string
    {
        $shell = '{% block template %}{% endblock %}';
        $loader = new ChainLoader([
            new ArrayLoader(['layouts/main.twig' => $shell, '/layouts/main.twig' => $shell]),
            new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'),
        ]);
        $twig = new Environment($loader, ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('__', static fn (string $text): string => $text));
        $twig->addFunction(new TwigFunction('p__', static fn (string $context, string $text): string => $text));
        $twig->registerUndefinedFunctionCallback(
            static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): string => '')
        );
        $twig->registerUndefinedFilterCallback(
            static fn (string $name): TwigFilter => new TwigFilter($name, static fn ($value = null) => $value)
        );

        return $twig->render($template, []);
    }

    private function dom(string $html): DOMXPath
    {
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
