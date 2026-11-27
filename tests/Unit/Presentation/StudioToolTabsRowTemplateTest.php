<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * The tool tabs over the box (#439, 27/11): small text and a short gap under
 * them, so the row does not cost the box its room. The real Twig is rendered.
 */
final class StudioToolTabsRowTemplateTest extends TestCase
{
    public function testTheRowIsCompact(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'));
        $twig->addFunction(new TwigFunction('__', static fn (string $m): string => $m));
        $twig->addFunction(new TwigFunction('p__', static fn (string $c, string $m): string => $m));
        $html = $twig->render('snippets/media-composer.twig', [
            'plan' => 'video',
            'submit' => 'submit()',
            'placeholder' => 'promptPlaceholder()',
            'option' => ['features' => ['prompt_composer' => []], 'billing' => ['usage_mode' => 'unpaced']],
            'workspace' => ['subscription' => ['plan' => ['config' => ['video' => ['is_enabled' => true]]]]],
        ]);

        self::assertMatchesRegularExpression('/<div class="[^"]*\bgap-0\.5\b[^"]*\bmb-1\b[^"]*" role="tablist"/', $html, 'a short gap under the row');
        self::assertMatchesRegularExpression('/role="tab" class="[^"]*\bpx-2\.5 h-7 text-xs\b[^"]*"/', $html, 'small tabs');
        self::assertStringNotContainsString('h-8 text-sm whitespace-nowrap', $html);
        self::assertMatchesRegularExpression('/<i class="text-sm ti" :class="tab\.icon">/', $html, 'a small icon');
    }
}
