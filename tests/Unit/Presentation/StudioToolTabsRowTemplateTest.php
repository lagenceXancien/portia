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
        self::assertStringContainsString('<i class="text-sm ti" :class="tab.icon">', $html, 'a small icon');
        // The box: a short padding under the row, a short gap above it, no height forced beyond its content.
        self::assertStringContainsString('<div class="bg-main relative px-4 pt-4 pb-3 rounded-3xl border border-line has-[[contenteditable]:focus]:shadow-lg has-[[contenteditable]:focus]:shadow-content/10 flex flex-col gap-3 shadow-xs min-h-24 ', $html, 'a tight box');
        self::assertStringNotContainsString('min-h-[7.625rem]', $html);
        // The prompt's type is the small one: the wrapper carries the class the stylesheet sizes.
        self::assertStringContainsString('cursor-text me-[0.875rem] composer-compact" @click="$refs.prompt.focus()">', $html, 'small type in the box');
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/assets/css/input.css');
        self::assertMatchesRegularExpression('/\.composer-compact \.composer-input-editable \{\s*@apply text-sm;/', $css);
    }

    public function testTheFooterIsSmall(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/sections/footer.twig');

        self::assertStringContainsString('<footer class="py-2 text-[0.6875rem] text-center', $source);
    }
}
