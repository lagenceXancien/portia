<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * The line under a Studio's box (27/11, after a chat composer's): the « + » and
 * the project on the left, the copyright in the middle, the model and its cost
 * on the right; the box keeps the prompt, the settings and the send button. A
 * hosted box keeps everything in its row. The real Twig is rendered.
 */
final class StudioFooterLineTemplateTest extends TestCase
{
    public function testTheStudioBoxSendsThePlusTheProjectTheModelAndTheCostToTheLineUnderIt(): void
    {
        $html = $this->renderComposer(['footer_line' => true, 'attachments' => true, 'project' => true, 'styles' => true]);

        $line = strpos($html, 'data-testid="studio-footer-line"');
        self::assertNotFalse($line, 'the line under the box');
        [$box, $under] = [substr($html, 0, $line), substr($html, $line)];

        $start = strpos($under, 'data-testid="studio-footer-start"');
        $copyright = strpos($under, 'data-testid="studio-footer-copyright"');
        $end = strpos($under, 'data-testid="studio-footer-end"');
        self::assertTrue($start !== false && $copyright !== false && $end !== false && $start < $copyright && $copyright < $end, 'left, middle, right');

        $left = substr($under, $start, $copyright - $start);
        self::assertStringContainsString('data-testid="studio-plus-button"', $left);
        self::assertStringContainsString('data-testid="studio-project-open"', $left);

        $middle = substr($under, $copyright, $end - $copyright);
        self::assertStringContainsString('All rights reserved.', $middle);
        self::assertStringContainsString('Version 5.1.0', $middle);

        $right = substr($under, $end);
        self::assertStringContainsString("modal.open('models')", $right);
        self::assertStringContainsString('<x-credit', $right);

        // Gone from the box: the « + », the model, the cost; the settings and the send stay.
        self::assertStringNotContainsString('data-testid="studio-plus-button"', $box);
        self::assertStringNotContainsString("modal.open('models')", $box);
        self::assertStringNotContainsString('<x-credit', $box);
        self::assertStringContainsString('aria-label="Number of times"', $box);
        self::assertStringContainsString('type="submit"', $box);
        self::assertSame(1, substr_count($html, 'data-testid="studio-plus-button"'));
        self::assertSame(1, substr_count($html, "modal.open('models')"));

        // The sizes' hooks (27/11, studio-bar.css): the prompt, the line, the model, the cost.
        self::assertStringContainsString('me-[0.875rem] studio-prompt"', $box);
        self::assertStringContainsString('grow studio-settings-row max-sm:flex-nowrap', $box);
        self::assertStringContainsString('<div class="bg-main relative p-4 rounded-3xl border border-line studio-box', $box);
        self::assertMatchesRegularExpression('/\.studio-box \{\s*padding-bottom: 8px;/', (string) file_get_contents(dirname(__DIR__, 3) . '/resources/assets/css/studio-bar.css'));
        self::assertStringContainsString('studio-footer-line max-sm:grid-cols-[auto_1fr]" data-testid="studio-footer-line"', $html);
        self::assertStringContainsString('data-studio-model', $right);
        self::assertStringContainsString('data-studio-cost', $right);
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/assets/css/studio-bar.css');
        self::assertMatchesRegularExpression('/\.studio-prompt \.composer-input-editable \{\s*font-size: 15px;/', $css);
        self::assertMatchesRegularExpression('/\.studio-footer-line \{\s*font-size: 13px;/', $css);
        self::assertStringContainsString("@import './studio-bar.css';", (string) file_get_contents(dirname(__DIR__, 3) . '/resources/assets/css/index.css'));
    }

    public function testAHostedBoxKeepsItsRowAndHasNoLine(): void
    {
        $html = $this->renderComposer(['attachments' => true, 'styles' => true, 'studio_modal_prefix' => 'tl-studio-']);

        self::assertStringNotContainsString('data-testid="studio-footer-line"', $html);
        self::assertStringContainsString('data-testid="studio-plus-button"', $html);
        self::assertStringContainsString("modal.open('tl-studio-models')", $html);
        self::assertStringContainsString('<x-credit', $html);
        self::assertStringNotContainsString('All rights reserved.', $html);
        self::assertStringNotContainsString('studio-prompt', $html, 'a hosted box keeps its prompt size');
        self::assertStringNotContainsString('studio-settings-row', $html, 'and its settings size');
        self::assertStringNotContainsString('studio-box', $html, 'and its padding');
    }

    public function testTheStudioPagesAskForTheLineAndDropTheirFooter(): void
    {
        $root = dirname(__DIR__, 3) . '/resources/views/';
        foreach (['imagine', 'video', 'composer'] as $page) {
            $source = (string) file_get_contents($root . 'templates/app/' . $page . '.twig');
            self::assertStringContainsString('footer_line: true', $source, $page);
            self::assertStringNotContainsString('sections/footer.twig', $source, $page . ' still has its footer');
        }
        $footer = $this->twig()->render('sections/footer.twig', ['version' => '5.1.0']);
        self::assertStringContainsString('All rights reserved.', $footer);
    }

    /** @param array<string,mixed> $extra */
    private function renderComposer(array $extra): string
    {
        return $this->twig()->render('snippets/media-composer.twig', [
            'plan' => 'video',
            'submit' => 'submit()',
            'placeholder' => 'promptPlaceholder()',
            'version' => '5.1.0',
            'option' => ['features' => ['prompt_composer' => []], 'billing' => ['usage_mode' => 'unpaced']],
            'workspace' => ['subscription' => ['plan' => ['config' => ['video' => ['is_enabled' => true]]]]],
        ] + $extra);
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'));
        $twig->addFunction(new TwigFunction('__', static fn (string $m, mixed ...$a): string => $a === [] ? $m : sprintf($m, ...$a)));
        $twig->addFunction(new TwigFunction('p__', static fn (string $c, string $m): string => $m));

        return $twig;
    }
}
