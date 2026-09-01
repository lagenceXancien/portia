<?php

declare(strict_types=1);

namespace Migrations\Update;

use Easy\Container\Attributes\Inject;
use Option\Application\Commands\SaveOptionCommand;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Migrations\MigrationInterface;

final class Version43400 implements MigrationInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        #[Inject('config.dirs.private')]
        private string $privateDirectory,
        #[Inject('config.dirs.private_uploads')]
        private string $uploadsDirectory,
        #[Inject('config.dirs.private_embeddings')]
        private string $embeddingsDirectory,
        #[Inject('option.features')]
        private array $features = [],
    ) {
    }

    public function up(): void
    {
        foreach (
            [
            $this->privateDirectory,
            $this->uploadsDirectory,
            $this->embeddingsDirectory,
            ] as $directory
        ) {
            if (!is_dir($directory)) {
                mkdir($directory, 0700, true);
            }
            @chmod($directory, 0700);
        }

        $features = $this->features;
        $features['chat'] ??= [];
        $maxToolRounds = (int) ($features['chat']['max_tool_rounds'] ?? 8);
        $features['chat']['max_tool_rounds'] = max(1, min(20, $maxToolRounds));
        $this->dispatcher->dispatch(new SaveOptionCommand(
            'features',
            json_encode(
                $features,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            )
        ));
    }
}
