<?php

declare(strict_types=1);

namespace Avatawork\Loops;

use Avatawork\Loops\Exceptions\EmailNotVerifiedException;
use Cron\Domain\Events\CronEvent;
use Easy\Container\Attributes\Inject;
use Option\Application\Commands\SaveOptionCommand;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use Traversable;
use User\Application\Commands\ListUsersCommand;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;

class SyncContacts
{
    public function __construct(
        private Api $api,
        private Dispatcher $dispatcher,

        #[Inject('option.loops.sync.status')]
        private ?string $status = null,

        #[Inject('option.loops.sync.cursor_id')]
        private ?string $cursorId = null,

        #[Inject('option.loops.sync.synced')]
        private ?int $synced = null,

        #[Inject('option.loops.sync.failed')]
        private ?int $failed = null,

        #[Inject('option.loops.sync.skipped')]
        private ?int $skipped = null,
    ) {}

    public function __invoke(CronEvent $event)
    {
        if ($this->status !== 'processing') {
            return;
        }

        $cursor = $this->getCursor();

        $cmd = new ListUsersCommand();
        $cmd->setOrderBy('id', 'asc');

        if ($cursor) {
            $cmd->setCursor((string) $cursor->getId()->getValue());
        }

        $cmd->setLimit(50);

        /** @var Traversable<UserEntity> */
        $users = $this->dispatcher->dispatch($cmd);

        $newCursor = null;
        $processed = 0;

        foreach ($users as $user) {
            $newCursor = $user;

            try {
                $this->api->pushContact($user);
                $this->synced++;
            } catch (EmailNotVerifiedException) {
                $this->skipped++;
            } catch (Throwable) {
                $this->failed++;
            }

            $processed++;
        }

        if ($processed === 0) {
            // Save new cursor
            $cmd = new SaveOptionCommand(
                'loops',
                json_encode([
                    'sync' => [
                        'status' => 'completed'
                    ]
                ])
            );

            $this->dispatcher->dispatch($cmd);
            return;
        }

        // Save new cursor
        $cmd = new SaveOptionCommand(
            'loops',
            json_encode([
                'sync' => [
                    'cursor_id' => $newCursor ? $newCursor->getId() : null,
                    'synced' => $this->synced,
                    'failed' => $this->failed,
                    'skipped' => $this->skipped,
                ]
            ])
        );

        $this->dispatcher->dispatch($cmd);
    }

    /** @return null|UserEntity */
    private function getCursor(): ?UserEntity
    {
        if (!$this->cursorId) {
            return null;
        }

        try {
            $cmd = new ReadUserCommand($this->cursorId);

            /** @var UserEntity */
            $user = $this->dispatcher->dispatch($cmd);
        } catch (Throwable $th) {
            return null;
        }

        return $user;
    }
}
