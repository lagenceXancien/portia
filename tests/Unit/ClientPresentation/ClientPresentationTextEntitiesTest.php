<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use ClientPresentation\Application\Services\ClientPresentationRenderer;
use PHPUnit\Framework\TestCase;

/** Seen on the recette (22/11): « l&#039;offre » showed as such; stored text is HTML, its entities are kept once. */
final class ClientPresentationTextEntitiesTest extends TestCase
{
    public function testAnEntityInTheStoredTextIsNotEscapedTwice(): void
    {
        $html = (new ClientPresentationRenderer())->exportHtml('Où on en est', ['blocks' => [
            ['type' => 'paragraph', 'data' => ['text' => 'Le texte de l&#039;offre &amp; ses <b>visuels</b> <script>x</script>']],
        ]]);

        self::assertStringContainsString('Le texte de l&#039;offre &amp; ses <b>visuels</b> &lt;script&gt;x&lt;/script&gt;', $html);
        self::assertStringNotContainsString('&amp;#039;', $html);
    }
}
