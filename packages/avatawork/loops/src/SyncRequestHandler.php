<?php

declare(strict_types=1);

namespace Avatawork\Loops;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Application\Commands\DeleteOptionCommand;
use Option\Application\Commands\SaveOptionCommand;
use Presentation\RequestHandlers\Admin\AbstractAdminViewRequestHandler;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Route(path: '/plugins/avatawork/loops/sync/[start|stop|pause|resume:action]/', method: RequestMethod::POST)]
class SyncRequestHandler extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,

        #[Inject('option.loops.api_key')]
        private ?string $apiKey = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->apiKey) {
            return new RedirectResponse('/admin/plugins/avatawork/loops/keys');
        }

        $action = $request->getAttribute('action');

        if ($action === 'stop') {
            $cmd = new DeleteOptionCommand('loops.sync');
        } else {
            $key = 'loops';
            if ($action === 'start' || $action === 'resume') {
                $status = 'processing';
            } else if ($action === 'pause') {
                $status = 'paused';
            }

            $data = [
                'sync' => [
                    'status' => $status,
                ]
            ];

            if ($action === 'start') {
                $data['sync']['cursor_id'] = null;
                $data['sync']['synced'] = 0;
                $data['sync']['failed'] = 0;
                $data['sync']['skipped'] = 0;
            }

            $cmd = new SaveOptionCommand($key, json_encode($data));
        }

        $this->dispatcher->dispatch($cmd);

        return new RedirectResponse('/admin/plugins/avatawork/loops');
    }
}
