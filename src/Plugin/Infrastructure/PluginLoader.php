<?php

declare(strict_types=1);

namespace Plugin\Infrastructure;

use Easy\Container\Attributes\Inject;
use Plugin\Domain\Context;
use Plugin\Domain\Exceptions\PluginInterfaceNotImplementedException;
use Plugin\Domain\PluginInterface;
use Plugin\Domain\PluginWrapper;
use Plugin\Domain\Repositories\PluginRepositoryInterface;
use Plugin\Domain\ValueObjects\Status;
use Plugin\Domain\ValueObjects\Type;
use Psr\Container\ContainerInterface;

class PluginLoader
{
    public function __construct(
        private ContainerInterface $container,
        private PluginRepositoryInterface $repo,

        #[Inject('option.theme')]
        private string $theme = 'avatawork/default',
    ) {
    }

    public function load(Context $context): PluginWrapper
    {
        if ($context->type == Type::THEME) {
            $context->setStatus(
                $context->name->value === $this->theme
                    ? Status::ACTIVE
                    : Status::INACTIVE
            );
        }

        // Failed plugin: add stub to repo so admin UI still shows it
        if ($context->health !== null) {
            $pw = new PluginWrapper($context, null);
            $this->repo->add($pw);
            return $pw;
        }

        $plugin = null;

        if ($context->entryClass->value) {
            $plugin = $this->container->get($context->entryClass->value);
        }

        if ($plugin && !($plugin instanceof PluginInterface)) {
            throw new PluginInterfaceNotImplementedException();
        }

        $pw = new PluginWrapper($context, $plugin);
        $this->repo->add($pw);

        return $pw;
    }
}
