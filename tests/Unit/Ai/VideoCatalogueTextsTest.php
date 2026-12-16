<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;

/** R-C7: users copy the catalogue examples as-is, so they must match fal.ai's published schema. */
final class VideoCatalogueTextsTest extends TestCase
{
    private const O3 = ['fal-ai/kling-video/o3/standard', 'fal-ai/kling-video/o3/pro', 'fal-ai/kling-video/o3/4k'];

    /** The keys fal.ai accepts on a Kling O3 element. */
    private const ELEMENT_KEYS = ['frontal_image_url', 'reference_image_urls', 'video_url', 'voice_id'];

    /** @return array<string, array<string, mixed>> */
    private function models(): array
    {
        $models = [];
        $walk = function (mixed $node) use (&$walk, &$models): void {
            if (!is_array($node)) { return; }
            if (isset($node['key'], $node['type'], $node['name']) && is_string($node['key'])) { $models[$node['key']] = $node; }
            foreach ($node as $child) { $walk($child); }
        };
        foreach ($this->registryFiles() as $file) {
            $walk(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
        }

        return $models;
    }

    /** @return list<string> */
    private function registryFiles(): array
    {
        $dir = dirname(__DIR__, 3) . '/config/registry/';

        return [$dir . 'import.json', $dir . 'base.json'];
    }

    /** @return list<mixed> the parsed placeholder of a json param, on every config of the model */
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

    private static function assertNonEmptyList(mixed $value, string $message): void
    {
        self::assertTrue(is_array($value) && array_is_list($value) && $value !== [], $message);
    }

    public function testKlingO3MultiPromptExampleUsesPromptAndDuration(): void
    {
        $models = $this->models();
        foreach (self::O3 as $key) {
            $examples = $this->examples($models[$key], 'multi_prompt');
            self::assertNotEmpty($examples, $key);
            foreach ($examples as $shots) {
                self::assertNonEmptyList($shots, "$key: the example must be a non-empty list of shots");
                foreach ($shots as $shot) {
                    self::assertEqualsCanonicalizing(['prompt', 'duration'], array_keys($shot), $key);
                    self::assertIsString($shot['prompt']);
                    self::assertNotSame('', trim($shot['prompt']), $key);
                    // fal's enum is the strings "1".."15": an integer is not accepted.
                    self::assertIsString($shot['duration'], $key);
                    self::assertContains($shot['duration'], array_map('strval', range(1, 15)), $key);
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
                // The studio builds each new element from the first example's keys (jsonItemTemplate).
                self::assertNonEmptyList($elements, "$key: the example must be a non-empty list of elements");
                foreach ($elements as $element) {
                    self::assertIsArray($element, $key);
                    self::assertSame([], array_values(array_diff(array_keys($element), self::ELEMENT_KEYS)), "$key: key unknown to fal");
                    self::assertArrayHasKey('frontal_image_url', $element, $key);
                    self::assertMatchesRegularExpression('#^https://#', (string) $element['frontal_image_url'], $key);
                    self::assertArrayHasKey('reference_image_urls', $element, $key);
                    self::assertNonEmptyList($element['reference_image_urls'], "$key: reference_image_urls is a list of 1 to 3 URLs");
                    self::assertLessThanOrEqual(3, count($element['reference_image_urls']), $key);
                    foreach ($element['reference_image_urls'] as $url) {
                        self::assertMatchesRegularExpression('#^https://#', (string) $url, $key);
                    }
                }
            }
        }
    }

    public function testGrokVideoDescriptionOnlyPromisesWhatPortiaOffers(): void
    {
        $description = $this->models()['grok-imagine-video']['description'];
        self::assertDoesNotMatchRegularExpression(
            '/transform|\bmodifi|\bédit|\bedit|remix|retouch|video[- ]to[- ]video|vidéo existante|vos vidéos|vidéo source/iu',
            $description,
        );
        self::assertStringContainsString('vidéos', $description);
    }

    /** No "?" or mojibake in place of an accent, in any text a user reads, anywhere in the registry. */
    public function testNoUserFacingTextHasBrokenAccents(): void
    {
        $bad = [];
        $walk = function (mixed $node, string $path) use (&$walk, &$bad): void {
            if (!is_array($node)) { return; }
            foreach ($node as $k => $v) {
                if (is_string($v) && in_array($k, ['description', 'label', 'name', 'help'], true)
                    && preg_match('/\p{L}\?|\?\p{L}|Ã|â€|\x{FFFD}/u', $v)) {
                    $bad[] = "$path.$k: $v";
                }
                $walk($v, "$path.$k");
            }
        };
        foreach ($this->registryFiles() as $file) {
            $walk(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), basename($file));
        }

        self::assertSame([], $bad);
    }
}
