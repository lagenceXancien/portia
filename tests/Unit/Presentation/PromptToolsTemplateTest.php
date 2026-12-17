<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * #448: Surprise me / Enhance / Undo are rendered in a row under the prompt,
 * never inside the field and never inside the block that hides when the
 * attachments are opened out, and only where the promptTools mixin lives.
 * The real Twig is rendered, not read as text.
 */
final class PromptToolsTemplateTest extends TestCase
{
    public function testToolsAreRenderedUnderTheFieldNotInsideIt(): void
    {
        $html = $this->renderComposer('imagine');
        [$field, $after] = $this->splitAtField($html);

        foreach (['enhance()', 'surprise()', 'undoPrompt()', 'data-prompt-tools', 'data-trailing-action', 'data-placeholder-overlay'] as $needle) {
            self::assertStringNotContainsString($needle, $field, "$needle must not be inside the field");
        }

        // The field's own scroll box closes before the tools row opens.
        $boxEnd = strpos($html, '</x-composer-input>');
        $row = strpos($html, 'data-prompt-tools');
        self::assertNotFalse($row);
        self::assertGreaterThan((int) $boxEnd, $row);

        self::assertMatchesRegularExpression('/<button[^\n]*@click="surprise\(\)"[^\n]*data-prompt-surprise/', $after);
        self::assertMatchesRegularExpression('/<button[^\n]*@click="enhance\(\)"[^\n]*data-prompt-enhance/', $after);
        self::assertMatchesRegularExpression('/<button[^\n]*@click="undoPrompt\(\)"[^\n]*data-prompt-undo/', $after);
    }

    public function testShowRulesSurpriseOnEmptyEnhanceFromThreeCharacters(): void
    {
        $html = $this->renderComposer('imagine');

        self::assertMatchesRegularExpression('/<button[^\n]*@click="surprise\(\)"[^\n]*x-show="!prompt"/', $html);
        self::assertMatchesRegularExpression('/<button[^\n]*@click="enhance\(\)"[^\n]*x-show="\(prompt \|\| \'\'\)\.trim\(\)\.length >= 3"/', $html);
        self::assertMatchesRegularExpression('/<button[^\n]*@click="undoPrompt\(\)"[^\n]*x-show="canUndoPrompt\(\)"/', $html);
    }

    public function testUndoButtonUndoesAndNothingElseDoes(): void
    {
        $html = $this->renderComposer('imagine');

        self::assertSame(1, substr_count($html, '@click="undoPrompt()"'));
        self::assertSame(1, substr_count($html, '@click="enhance()"'));
        self::assertSame(1, substr_count($html, '@click="surprise()"'));
        self::assertMatchesRegularExpression('/<button[^\n]*@click="undoPrompt\(\)"[^\n]*data-prompt-undo/', $html);
    }

    public function testEachToolFollowsItsOwnFeatureFlag(): void
    {
        $onlySurprise = $this->renderComposer('imagine', true, false);
        self::assertStringContainsString('surprise()', $onlySurprise);
        self::assertStringNotContainsString('enhance()', $onlySurprise);
        self::assertStringContainsString('undoPrompt()', $onlySurprise);

        $onlyEnhance = $this->renderComposer('imagine', false, true);
        self::assertStringContainsString('enhance()', $onlyEnhance);
        self::assertStringNotContainsString('surprise()', $onlyEnhance);
    }

    public function testButtonsAreLabelledAndPhonesKeepOnlyTheIcon(): void
    {
        $html = $this->renderComposer('imagine');

        foreach (['data-prompt-surprise', 'data-prompt-enhance', 'data-prompt-undo'] as $hook) {
            self::assertMatchesRegularExpression('/<button[^\n]*aria-label="[^"]+"[^\n]*' . $hook . '/', $html, $hook);
        }
        self::assertStringContainsString('<span class="max-sm:sr-only">Surprise me</span>', $html);
        self::assertStringContainsString('<span class="max-sm:sr-only">Enhance</span>', $html);
    }

    public function testAKeystrokeInTheFieldRetiresUndo(): void
    {
        $html = $this->renderComposer('imagine');

        self::assertMatchesRegularExpression('/<x-composer-input[^>]*@keydown="clearPromptUndo\(\$event\)"/s', $html);
    }

    public function testToolsStayWhenTheAttachmentsAreExpanded(): void
    {
        $html = $this->renderComposer('imagine', true, true, ['attachments' => true]);
        // The block runs up to the scroll arrow that follows it (#439: « More options » is the chip's name).
        // The attachments' own thumbnails sit in an earlier !attachmentsExpanded block (14/12): take the last one.
        $close = strpos($html, 'data-composer-scroll');
        self::assertNotFalse($close);
        $open = strrpos(substr($html, 0, $close), '<template x-if="!attachmentsExpanded">');
        self::assertNotFalse($open);
        $hidden = substr($html, $open, $close - $open);

        // The chips are in the block that steps aside; the tools are not.
        foreach (['enhance()', 'surprise()', 'undoPrompt()', 'data-prompt-tools'] as $needle) {
            self::assertStringNotContainsString($needle, $hidden);
        }
        // The model chip left the studios' bar on 14/12 (83984ce58, show_model: false); « More options » stays in it.
        self::assertStringContainsString('data-testid="studio-more-options"', $hidden, 'the chips are what the block hides');

        $tools = strpos($html, 'data-prompt-tools');
        self::assertNotFalse($tools);
        self::assertTrue($tools < $open || $tools > $close, 'the tools are outside the x-if block');
        // No other x-if wraps the row either: it opens before the form's own template closes.
        self::assertSame(1, substr_count(substr($html, 0, $tools), '<template x-if="form && adapter?.model">'));
        // The attachments' thumbnails (14/12) close their own block before it: only the form's template is still open.
        $before = substr($html, 0, $tools);
        self::assertSame(1, substr_count($before, '<template') - substr_count($before, '</template>'));
        // Nor does an x-show on the row's own tag hide it.
        $tag = substr($html, (int) strrpos(substr($html, 0, $tools), '<div'), 400);
        $tag = substr($tag, 0, (int) strpos($tag, '>') + 1);
        self::assertStringContainsString('data-prompt-tools', $tag);
        self::assertStringNotContainsString('attachmentsExpanded', $tag);
    }

    public function testUndoIsRetiredOnSubmitAndWhenThePromptOrTemplateChanges(): void
    {
        $html = $this->renderComposer('imagine');

        self::assertMatchesRegularExpression('/<form @submit\.prevent="clearPromptUndo\(\); submit\(\)"/', $html);
        self::assertStringContainsString('x-data="{ init() { this.watchPromptUndo() }, destroy() { this.clearPromptUndo() } }" data-prompt-tools', $html);
    }

    public function testMusicStudioHasNoPromptTools(): void
    {
        $html = $this->renderComposer('composer');

        foreach (['enhance()', 'surprise()', 'undoPrompt()', 'clearPromptUndo(', 'watchPromptUndo', 'data-prompt-tools'] as $needle) {
            self::assertStringNotContainsString($needle, $html);
        }
        self::assertMatchesRegularExpression('/<form @submit\.prevent="submit\(\)"/', $html);
    }

    public function testFeaturesOffRenderNoTools(): void
    {
        $html = $this->renderComposer('imagine', false, false);

        foreach (['enhance()', 'surprise()', 'undoPrompt()', 'clearPromptUndo(', 'watchPromptUndo', 'data-prompt-tools'] as $needle) {
            self::assertStringNotContainsString($needle, $html);
        }
    }

    public function testChatIslandHasNoPromptTools(): void
    {
        // The chat's Studio island includes the chip row and never the tools
        // (its component has no promptTools mixin).
        $root = dirname(__DIR__, 3);
        $island = (string) file_get_contents($root . '/resources/views/snippets/chat/studio-island.twig');
        self::assertStringNotContainsString('snippets/media-composer.twig', $island);
        self::assertStringNotContainsString('prompt_tools', $island);
        self::assertStringNotContainsString('data-prompt-tools', $island);

        $html = $this->twig()->render('snippets/composer-chips.twig', $this->context('imagine', true, true) + ['styles' => true]);
        foreach (['enhance()', 'surprise()', 'undoPrompt()', 'data-prompt-tools'] as $needle) {
            self::assertStringNotContainsString($needle, $html);
        }
    }

    /** @return array{0:string,1:string} */
    private function splitAtField(string $html): array
    {
        $start = strpos($html, '<x-composer-input');
        $end = strpos($html, '</x-composer-input>');
        self::assertNotFalse($start);
        self::assertNotFalse($end);

        return [substr($html, $start, $end - $start), substr($html, $end)];
    }

    /** @param array<string,mixed> $extra */
    private function renderComposer(string $plan, bool $surprise = true, bool $enhance = true, array $extra = []): string
    {
        return $this->twig()->render('snippets/media-composer.twig', $this->context($plan, $surprise, $enhance) + $extra);
    }

    /** @return array<string,mixed> */
    private function context(string $plan, bool $surprise, bool $enhance): array
    {
        return [
            'plan' => $plan,
            'submit' => 'submit()',
            'placeholder' => 'promptPlaceholder()',
            'option' => [
                'features' => ['prompt_composer' => [
                    'surprise_enabled' => $surprise,
                    'enhance_enabled' => $enhance,
                ]],
                'billing' => ['usage_mode' => 'unpaced'],
            ],
            'workspace' => ['subscription' => ['plan' => ['config' => [$plan => ['is_enabled' => true]]]]],
        ];
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'));
        $twig->addFunction(new TwigFunction('__', static fn (string $m): string => $m));
        $twig->addFunction(new TwigFunction('p__', static fn (string $c, string $m): string => $m));
        $twig->addFunction(new TwigFunction('n__', static fn (string $s, string $p, int $n): string => $n === 1 ? $s : $p));

        return $twig;
    }
}
