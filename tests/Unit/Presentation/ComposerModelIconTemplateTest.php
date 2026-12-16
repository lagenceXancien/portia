<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * The music page builds its model list from the raw registry. With DEBUG on,
 * Twig runs with strict_variables, so any key a composition model lacks must
 * be read with a default, or the page answers HTTP 500.
 */
final class ComposerModelIconTemplateTest extends TestCase
{
    public function testCompositionModelWithoutIconRendersWithNullIcon(): void
    {
        $adapters = $this->renderAdapters(null);

        self::assertCount(1, $adapters);
        $models = $adapters[0]['models'];
        self::assertCount(1, $models);
        self::assertSame('vendor/music-model', $models[0]['key']);
        self::assertArrayHasKey('icon', $models[0]);
        self::assertNull($models[0]['icon']);
        self::assertSame('/assets/icons/provider.svg', $models[0]['provider']['icon']);
        self::assertTrue($models[0]['is_enabled']);
        self::assertTrue($models[0]['is_available']);
        self::assertSame(0, $models[0]['estimation']);
    }

    public function testPlanGrantedCompositionModelWithoutIconRenders(): void
    {
        $adapters = $this->renderAdapters([
            'plan' => [
                'config' => [
                    'models' => ['vendor/music-model' => true],
                    'composer' => ['is_enabled' => false],
                ],
            ],
        ]);

        $model = $adapters[0]['models'][0];
        self::assertSame('vendor/music-model', $model['key']);
        self::assertNull($model['icon']);
        self::assertTrue($model['is_enabled']);
    }

    public function testEveryCompositionModelOfTheShippedRegistryRenders(): void
    {
        $root = dirname(__DIR__, 3);
        $registry = json_decode(
            (string) file_get_contents($root . '/config/registry/base.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $expected = [];
        foreach ($registry['directory'] as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if (($model['type'] ?? null) === 'composition') {
                    $expected[] = $model['key'];
                }
            }
        }
        self::assertNotEmpty($expected);

        $adapters = $this->decode($this->render($registry['directory'], null));

        $keys = [];
        foreach ($adapters as $adapter) {
            foreach ($adapter['models'] as $model) {
                self::assertArrayHasKey('icon', $model);
                $keys[] = $model['key'];
            }
        }
        self::assertSame($expected, $keys);
    }

    /**
     * @param array<string,mixed>|null $subscription
     * @return list<array<string,mixed>>
     */
    private function renderAdapters(?array $subscription): array
    {
        return $this->decode($this->render([
            [
                'key' => 'vendor',
                'models' => [
                    [
                        'type' => 'image',
                        'key' => 'vendor/image-model',
                        'name' => 'Image model',
                    ],
                    [
                        'type' => 'composition',
                        'key' => 'vendor/music-model',
                        'name' => 'Music model',
                        'description' => 'Composes a track.',
                        'provider' => [
                            'name' => 'Vendor',
                            'icon' => '/assets/icons/provider.svg',
                        ],
                        'config' => ['params' => []],
                        'enabled' => true,
                    ],
                ],
            ],
        ], $subscription));
    }

    /**
     * @param list<array<string,mixed>> $directory
     * @param array<string,mixed>|null $subscription
     */
    private function render(array $directory, ?array $subscription): string
    {
        $root = dirname(__DIR__, 3);
        $twig = new Environment(new ChainLoader([
            // The real layout pulls the whole app shell; this one prints
            // only what the composer template hands to Alpine.
            new ArrayLoader(['/layouts/main.twig' => '{{ xdata }}']),
            new FilesystemLoader($root . '/resources/views'),
        ]), [
            'debug' => true,
            'strict_variables' => true,
        ]);
        self::assertTrue($twig->isStrictVariables());
        $twig->addFunction(new TwigFunction(
            '__',
            static fn (string $message): string => $message
        ));
        $twig->addFunction(new TwigFunction(
            'p__',
            static fn (string $context, string $message): string => $message
        ));

        return $twig->render('templates/app/composer.twig', [
            'config' => ['model' => ['registry' => ['directory' => $directory]]],
            'workspace' => ['subscription' => $subscription],
            'option' => [],
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function decode(string $output): array
    {
        self::assertStringStartsWith('composer(', trim($output));
        $start = strpos($output, '[');
        $end = strrpos($output, ']');
        self::assertNotFalse($start);
        self::assertNotFalse($end);

        return json_decode(
            substr($output, $start, $end - $start + 1),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }
}
