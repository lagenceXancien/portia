<?php

declare(strict_types=1);

namespace Tests\Unit\VisualStudio;

use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\VisualStudioSharedProjectResource;
use Tests\Support\Fixtures;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

/**
 * La projection publique est une liste blanche : ce qu'elle ne nomme pas
 * ne sort jamais, quel que soit ce que le frontend a stocké dans le nœud.
 */
final class VisualStudioSharedProjectResourceTest extends TestCase
{
    private function project(): VisualStudioProjectEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new VisualStudioProjectEntity($workspace, $user, 'Public Canvas', [
            'nodes' => [[
                'id' => 'node-1',
                'type' => 'mediaNode',
                'position' => ['x' => 12, 'y' => 34],
                'width' => 320,
                'data' => [
                    'title' => 'Visuel héros',
                    'role' => 'imageGeneration',
                    'prompt' => 'Safe public content',
                    'assistant_id' => 'private-assistant',
                    'internal_href' => '/app/assistants/private-assistant',
                    'error' => 'Provider said no',
                    'output' => [
                        'object' => 'image',
                        'model' => 'fal-ai/secret-model',
                        'cost' => 55.5,
                        'params' => ['prompt' => 'compiled secret prompt'],
                        'meta' => ['provider_output_url' => 'https://fal.run/private/raw.png'],
                        'user' => ['id' => 'user-1', 'first_name' => 'Yves'],
                        'output_file' => ['url' => 'https://cdn.example/public.png', 'width' => 1024, 'height' => 1024],
                    ],
                    'runs' => [['prompt' => 'old secret prompt', 'cost' => 12]],
                    'reviewComments' => [[
                        'id' => 'c1',
                        'author' => 'Flo Diallo',
                        'authorId' => 'user-2',
                        'authorAvatar' => 'https://cdn.example/avatars/user-2.png',
                        'body' => 'Plus de lumière.',
                    ]],
                ],
            ]],
            'edges' => [['id' => 'e1', 'source' => 'node-1', 'target' => 'node-1', 'data' => ['secret' => 1]]],
            'runLog' => [['message' => 'ran secret prompt']],
        ]);
        $project->setMetadata([
            'work_folder_id' => 'private-folder',
            'work_folder_name' => 'Private client',
            'read_only_share' => ['enabled' => true, 'token' => 'secret-token'],
            'visual_studio_run_log' => [['message' => 'secret log']],
        ]);

        return $project;
    }

    public function testOnlyWhitelistedFieldsLeave(): void
    {
        $resource = (new VisualStudioSharedProjectResource($this->project()))->jsonSerialize();
        $encoded = json_encode($resource, JSON_THROW_ON_ERROR);

        foreach ([
            'private-assistant', 'private-folder', 'Private client', 'secret-token', 'secret log',
            'fal-ai/secret-model', '55.5', 'compiled secret prompt', 'fal.run', 'user-1', 'Yves',
            'old secret prompt', 'user-2', 'avatars', 'Provider said no', 'ran secret prompt', '"secret"',
            '/app/', '/api/',
        ] as $private) {
            self::assertStringNotContainsString($private, $encoded, "« {$private} » ne doit pas sortir.");
        }

        $node = $resource['flow']['nodes'][0];
        self::assertSame('Safe public content', $node['data']['prompt']);
        self::assertSame('Visuel héros', $node['data']['title']);
        self::assertSame(320, $node['width']);
        self::assertSame('https://cdn.example/public.png', $node['data']['output']['output_file']['url']);
        self::assertSame('image', $node['data']['output']['type']);
        self::assertSame([['id' => 'c1', 'author' => 'Flo Diallo', 'body' => 'Plus de lumière.']], $node['data']['reviewComments']);
        self::assertSame(['id' => 'e1', 'source' => 'node-1', 'target' => 'node-1'], $resource['flow']['edges'][0]);
        self::assertSame([], $resource['metadata']);
    }

    /**
     * #449: a canvas now stores, for each creation, its author's id and the
     * download route of its files. The studio no longer stores their download
     * name, which can hold a private work folder's name, but a canvas written
     * by hand or by an older build may; none of it reaches the public link.
     */
    public function testTheDownloadRouteNameAndAuthorOfACreationStayPrivate(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $file = static fn (int $n) => [
            'id' => 'file-' . $n,
            'url' => 'https://cdn.example/' . $n . '.png',
            'width' => 1024,
            'height' => 768,
            'download_url' => '/api/library/images/item-1/files/file-' . $n . '/content',
            'download_name' => 'Dossier-client-secret_Affiche_2026-12-01_' . $n . '.png',
        ];
        $project = new VisualStudioProjectEntity($workspace, $user, 'Public Canvas', [
            'nodes' => [[
                'id' => 'node-1',
                'type' => 'mediaNode',
                'position' => ['x' => 0, 'y' => 0],
                'data' => [
                    'title' => 'Visuel',
                    'output' => [
                        'object' => 'image',
                        'user' => ['id' => 'author-uuid'],
                        'output_file' => $file(1),
                        'output_files' => [$file(1), $file(2)],
                    ],
                ],
            ]],
            'edges' => [],
        ]);

        $resource = (new VisualStudioSharedProjectResource($project))->jsonSerialize();
        $encoded = json_encode($resource, JSON_THROW_ON_ERROR);

        foreach (['download', 'Dossier-client-secret', 'author-uuid', '/content', 'file-1', 'file-2'] as $private) {
            self::assertStringNotContainsString($private, $encoded, "« {$private} » ne doit pas sortir.");
        }
        self::assertSame(
            ['url' => 'https://cdn.example/1.png', 'width' => 1024, 'height' => 768],
            $resource['flow']['nodes'][0]['data']['output']['output_file'],
        );
    }
}
