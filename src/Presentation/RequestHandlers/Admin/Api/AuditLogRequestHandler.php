<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Application\Services\AdminJournal;

/**
 * GET /admin/api/audit: the back-office log, newest first (custom admin
 * roles, lot 5). Asks for admin.audit.view, in the route table of the
 * middleware. `event` keeps one kind of event, `before` reads the next page.
 */
#[Route('/audit', RequestMethod::GET)]
final class AuditLogRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private AdminJournal $journal)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $event = isset($query['event']) && $query['event'] !== '' ? (string) $query['event'] : null;
        if ($event !== null && !in_array($event, AdminJournal::EVENTS, true)) {
            throw new ValidationException('Unknown event.', 'event');
        }
        $before = isset($query['before']) && ctype_digit((string) $query['before']) ? (int) $query['before'] : null;
        $page = $this->journal->page($event, $before, (int) ($query['limit'] ?? 50));

        return new JsonResponse(['data' => $page['entries'], 'next' => $page['next']]);
    }
}
