<?php

declare(strict_types=1);

namespace Presentation\Authorization;

use Easy\Http\Message\StatusCode;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\ValueObjects\AdminPermission;

/**
 * The page an administrator sees on a page their role does not open: 403,
 * inside the admin layout with its menu, naming the missing right (custom
 * admin roles, lot 2). The API keeps its JSON 403.
 *
 * The authorization middleware runs before the view middleware of the page,
 * so the page is rendered here through the same view middleware.
 */
final class AdminForbiddenPage
{
    public const TEMPLATE = '/templates/admin/forbidden.twig';

    public function __construct(private ViewMiddleware $view)
    {
    }

    public function render(ServerRequestInterface $request, ?AdminPermission $missing): ResponseInterface
    {
        $response = new ViewResponse(
            self::TEMPLATE,
            ['missing_permission' => $missing?->value],
            StatusCode::FORBIDDEN,
        );

        return $this->view->process($request, new FixedResponseHandler($response));
    }
}
