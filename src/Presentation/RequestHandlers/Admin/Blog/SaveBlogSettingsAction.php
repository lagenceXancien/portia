<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSiteManager;
use Publication\Domain\Repositories\PublicationSiteRepositoryInterface;

#[Route(path: '/settings', method: RequestMethod::POST)]
class SaveBlogSettingsAction extends BlogAdminAction implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $manager,
        private PublicationSiteRepositoryInterface $sites,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = (array) ($request->getParsedBody() ?? []);
        $site = $this->manager->getOrCreate();

        $site->setTitle((string) ($payload['title'] ?? $site->getTitle()));
        $site->setDescription($payload['description'] ?? null);
        $site->setLogoUrl($payload['logo_url'] ?? null);
        $site->setSenderName($payload['sender_name'] ?? null);
        $site->setSenderEmail($payload['sender_email'] ?? null);
        $site->setReplyToEmail($payload['reply_to_email'] ?? null);
        $site->setFooterText($payload['footer_text'] ?? null);
        $site->setConsentText($payload['consent_text'] ?? null);
        $site->setDoubleOptIn(true);

        $this->sites->add($site)->flush();

        return new RedirectResponse('/admin/blog/settings?notice=saved');
    }
}
