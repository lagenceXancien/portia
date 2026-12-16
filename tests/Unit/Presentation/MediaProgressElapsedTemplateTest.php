<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/** The elapsed time of a generation in flight (recette 10/11, G6). */
final class MediaProgressElapsedTemplateTest extends TestCase
{
    public function testShowsTheElapsedTimeOfTheGivenStartWhenTheNoteIsOn(): void
    {
        $html = $this->render(['note' => 'true', 'created' => 'item.created_at']);

        self::assertStringContainsString('x-text="$elapsed(item.created_at)"', $html);
    }

    public function testShowsNoClockWhenNoStartIsGiven(): void
    {
        $html = $this->render(['note' => 'true']);

        self::assertStringNotContainsString('$elapsed', $html);
    }

    public function testShowsNoClockWhereTheNoteIsOff(): void
    {
        $html = $this->render(['size' => 40, 'created' => 'item.created_at']);

        self::assertStringNotContainsString('$elapsed', $html);
    }

    public function testTheCreationsFeedGivesItsItemsStart(): void
    {
        $feed = file_get_contents(dirname(__DIR__, 3) . '/resources/views/snippets/creations-feed.twig');

        self::assertMatchesRegularExpression(
            '/media-progress\.twig"\s+with\s+\{[^}]*created:\s*\'item\.created_at\'/',
            (string) $feed
        );
    }

    /** @param array<string,mixed> $context */
    private function render(array $context): string
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'));
        $twig->addFunction(new TwigFunction('__', static fn (string $message): string => $message));

        return $twig->render('snippets/media-progress.twig', $context);
    }
}
