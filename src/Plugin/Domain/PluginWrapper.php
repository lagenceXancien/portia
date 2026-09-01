<?php

declare(strict_types=1);

namespace Plugin\Domain;

use Plugin\Domain\ValueObjects\Status;

/**
 * Internal representation of the plugin instance
 */
class PluginWrapper
{
    public readonly ?PluginInterface $plugin;

    public function __construct(
        public readonly Context $context,
        ?PluginInterface $plugin = null,
    ) {
        $this->plugin = $plugin;
    }

    public function isBootable(bool $force = false): bool
    {
        return $this->plugin !== null
            && $this->context->getStatus() == Status::ACTIVE
            && ($this->context->health === null || $force);
    }
}
