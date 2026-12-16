<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\ViewResponse;
use Presentation\Services\BrainstormChatContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The conversation of the floating brainstorm panel, alone (23/11).
 *
 * Every Studio page rendered it inline — most of their weight — for a panel
 * most visits never open. The widget now fetches it the first time a thread
 * opens; the gates are the same as the pages' (BrainstormChatContext).
 */
#[Route(path: '/brainstorm-panel', method: RequestMethod::GET)]
class BrainstormPanelView extends AppView implements RequestHandlerInterface
{
    private const MODULES = ['imagine', 'video', 'composer', 'chat'];

    public function __construct(private BrainstormChatContext $brainstorm)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $module = (string) ($request->getQueryParams()['module'] ?? '');
        $data = in_array($module, self::MODULES, true)
            ? $this->brainstorm->forModule($module, '', $request->getAttribute(WorkspaceEntity::class))
            : [];

        if ($data === []) {
            throw new NotFoundException();
        }

        return new ViewResponse('/snippets/chat/floating-panel.twig', $data);
    }
}
