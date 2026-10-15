<?php

declare(strict_types=1);

namespace Migrations\Update;

use Easy\Container\Attributes\Inject;
use Option\Application\Commands\SaveOptionCommand;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Migrations\MigrationInterface;

/**
 * Upstream 5.0 renamed the chat image tool switch from `generate_image` to
 * `generate_media` and ships no data migration, expecting operators to switch
 * it back on. Avatawork carries the existing switch over instead, so chat keeps
 * generating images after the update. Plans are read past the same rename in
 * PlanConfig.
 */
final class Version50000Avatawork implements MigrationInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        #[Inject('option.features')]
        private array $features = [],
    ) {
    }

    public function up(): void
    {
        $tools = $this->features['tools'] ?? [];

        if (!isset($tools['generate_image']) || isset($tools['generate_media'])) {
            return;
        }

        $this->features['tools']['generate_media'] = $tools['generate_image'];

        $this->dispatcher->dispatch(new SaveOptionCommand(
            'features',
            json_encode($this->features, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        ));
    }
}
