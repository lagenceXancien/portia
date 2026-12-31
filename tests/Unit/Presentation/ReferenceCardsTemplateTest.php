<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * #450: the references of the media studios are a row of cards above the
 * prompt, drawn by the real composer template, and only where the studio takes
 * attachments. The pile of the old « + » block is gone from it.
 */
final class ReferenceCardsTemplateTest extends TestCase
{
    public function testTheCardsSitAboveThePromptField(): void
    {
        $html = $this->render(['attachments' => true]);

        $cards = strpos($html, 'data-reference-cards');
        $field = strpos($html, '<x-composer-input');

        self::assertNotFalse($cards);
        self::assertNotFalse($field);
        self::assertLessThan($field, $cards, 'the cards come before the prompt field');
    }

    public function testThePlusStaysBesideThePromptUnderTheCardsAndTheOldPileIsGone(): void
    {
        $html = $this->render(['attachments' => true]);

        $cards = (int) strpos($html, 'data-reference-cards');
        $field = (int) strpos($html, '<x-composer-input');
        $plus = strpos($html, '@click="addReference()"');
        self::assertNotFalse($plus);
        self::assertGreaterThan($cards, $plus, 'the « + » stays on the prompt\'s row, under the cards');
        self::assertLessThan($field, $plus, 'the « + » stays before the prompt field');
        self::assertStringNotContainsString('attachmentsExpanded = true', $html);
        self::assertStringNotContainsString('referenceItems().length > 3', $html);
    }

    public function testAStudioWithoutAttachmentsDrawsNoCards(): void
    {
        $html = $this->render([]);

        self::assertStringNotContainsString('data-reference-cards', $html);
        self::assertStringNotContainsString('addReference()', $html);
    }

    /** @param array<string,mixed> $extra */
    private function render(array $extra): string
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'));
        $twig->addFunction(new TwigFunction('__', static fn (string $m): string => $m));
        $twig->addFunction(new TwigFunction('p__', static fn (string $c, string $m): string => $m));
        $twig->addFunction(new TwigFunction('n__', static fn (string $s, string $p, int $n): string => $n === 1 ? $s : $p));

        return $twig->render('snippets/media-composer.twig', [
            'plan' => 'imagine',
            'submit' => 'submit()',
            'placeholder' => 'promptPlaceholder()',
            'option' => ['features' => ['prompt_composer' => []], 'billing' => ['usage_mode' => 'unpaced']],
            'workspace' => ['subscription' => ['plan' => ['config' => ['imagine' => ['is_enabled' => true]]]]],
        ] + $extra);
    }
}
