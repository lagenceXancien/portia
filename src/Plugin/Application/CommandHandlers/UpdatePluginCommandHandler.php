<?php

declare(strict_types=1);

namespace Plugin\Application\CommandHandlers;

use Plugin\Application\Commands\UpdatePluginCommand;
use Plugin\Application\Services\PluginHookRunner;
use Plugin\Domain\PluginWrapper;
use Plugin\Domain\Repositories\PluginRepositoryInterface;
use Plugin\Domain\ValueObjects\Status;
use Plugin\Infrastructure\PluginHealthStore;
use Shared\Infrastructure\CacheManager;

class UpdatePluginCommandHandler
{
    public function __construct(
        private PluginRepositoryInterface $repo,
        private CacheManager $cache,
        private PluginHealthStore $hs,
        private PluginHookRunner $hooks,
    ) {}

    public function handle(UpdatePluginCommand $cmd): PluginWrapper
    {
        $pw = $this->repo->ofName($cmd->name);

        $context = $pw->context;
        $context->setStatus($cmd->status);

        if ($cmd->status == Status::ACTIVE) {
            $this->hooks->activate($pw);
        } elseif ($cmd->status == Status::INACTIVE) {
            $this->hooks->deactivate($pw);
        }

        // When explicitly activating a plugin, clear any failed health record
        // so the plugin gets a fresh attempt on the next request
        if ($cmd->status === Status::ACTIVE) {
            $this->hs->clear($context);
        }

        // Clear cache
        $this->cache->clearCache();

        return $pw;
    }
}
