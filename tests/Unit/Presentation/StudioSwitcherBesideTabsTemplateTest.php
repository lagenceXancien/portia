<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * On a phone the studios' tab strip is centred over the head bar: the
 * studio's name beside it must give way, or the strip covers it.
 */
final class StudioSwitcherBesideTabsTemplateTest extends TestCase
{
    public function testNameAndChevronGiveWayToTheStripOnPhones(): void
    {
        $html = $this->render(['studio' => 'image', 'tabs' => '/snippets/tool-tabs.twig']);

        self::assertStringContainsString("'max-md:sr-only': !item &amp;&amp; showTabs()", $html);
        self::assertStringContainsString("'max-md:hidden': !item &amp;&amp; showTabs()", $html);
    }

    public function testNameStaysWhenTheStudioHasNoStrip(): void
    {
        $html = $this->render(['studio' => 'voice']);

        self::assertStringNotContainsString('max-md:', $html);
        self::assertStringNotContainsString('showTabs', $html);
    }

    /** @param array<string, string> $headConfig */
    private function render(array $headConfig): string
    {
        $twig = new Environment(
            new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'),
            ['strict_variables' => true, 'autoescape' => 'html'],
        );
        $twig->addFunction(new TwigFunction('p__', static fn(string $context, string $text): string => $text));

        return $twig->render('snippets/head/studio-switcher.twig', ['head_config' => $headConfig]);
    }
}
