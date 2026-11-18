<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;

/** R-C7: users copy the catalogue examples as-is, so they must match fal.ai's published schema. */
final class VideoCatalogueTextsTest extends TestCase
{
    private const O3 = ['fal-ai/kling-video/o3/standard', 'fal-ai/kling-video/o3/pro', 'fal-ai/kling-video/o3/4k'];

    /** @return array<string, array<string, mixed>> */
    private function models(): array
    {
        $models = [];
        $walk = function (mixed $node) use (&$walk, &$models): void {
            if (!is_array($node)) { return; }
            if (isset($node['key'], $node['type'], $node['name']) && is_string($node['key'])) { $models[$node['key']] = $node; }
            foreach ($node as $child) { $walk($child); }
        };
        foreach (['import.json', 'base.json'] as $file) {
            $walk(json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/' . $file), true));
        }

        return $models;
    }

    /** @return list<array<int, array<string, mixed>>> the parsed placeholder of a json param, on every config of the model */
    private function examples(array $model, string $param): array
    {
        $found = [];
        $walk = function (mixed $node) use (&$walk, &$found, $param): void {
            if (!is_array($node)) { return; }
            if (($node['key'] ?? null) === $param && isset($node['placeholder'])) {
                $found[] = json_decode($node['placeholder'], true, 512, JSON_THROW_ON_ERROR);
            }
            foreach ($node as $child) { $walk($child); }
        };
        $walk($model);

        return $found;
    }

    public function testKlingO3MultiPromptExampleUsesPromptAndDuration(): void
    {
        $models = $this->models();
        foreach (self::O3 as $key) {
            $examples = $this->examples($models[$key], 'multi_prompt');
            self::assertNotEmpty($examples, $key);
            foreach ($examples as $shots) {
                foreach ($shots as $shot) {
                    self::assertSame(['prompt', 'duration'], array_keys($shot), $key);
                    self::assertIsString($shot['prompt']);
                    self::assertContains((string) $shot['duration'], array_map('strval', range(1, 15)), $key);
                }
            }
        }
    }

    public function testKlingO3ElementsExampleUsesFrontalAndReferenceImages(): void
    {
        $models = $this->models();
        foreach (['fal-ai/kling-video/o3/standard', 'fal-ai/kling-video/o3/pro'] as $key) {
            $examples = $this->examples($models[$key], 'elements');
            self::assertNotEmpty($examples, $key);
            foreach ($examples as $elements) {
                foreach ($elements as $element) {
                    self::assertSame(['frontal_image_url', 'reference_image_urls'], array_keys($element), $key);
                    self::assertIsString($element['frontal_image_url']);
                    self::assertNotEmpty($element['reference_image_urls']);
                    self::assertLessThanOrEqual(3, count($element['reference_image_urls']));
                }
            }
        }
    }

    public function testGrokVideoDescriptionOnlyPromisesWhatPortiaOffers(): void
    {
        $description = $this->models()['grok-imagine-video']['description'];
        self::assertStringNotContainsStringIgnoringCase('transform', $description);
        self::assertStringContainsString('vidéos', $description);
    }

    public function testNoDescriptionHasQuestionMarksInPlaceOfAccents(): void
    {
        foreach ($this->models() as $key => $model) {
            self::assertDoesNotMatchRegularExpression('/\p{L}\?\p{L}/u', (string) ($model['description'] ?? ''), $key);
        }
    }
}
