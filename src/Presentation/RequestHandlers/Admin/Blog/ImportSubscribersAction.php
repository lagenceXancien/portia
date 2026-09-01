<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationSiteManager;
use Publication\Domain\Entities\PublicationSubscriberEntity;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;

#[Route(path: '/subscribers/import', method: RequestMethod::POST)]
class ImportSubscribersAction extends BlogAdminAction implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationSubscriberRepositoryInterface $subscribers,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = (array) ($request->getParsedBody() ?? []);
        if (!isset($payload['consent_confirmed'])) {
            return new RedirectResponse('/admin/blog/subscribers?notice=missing-consent');
        }

        $emails = $this->extractEmails($request, $payload);
        if ($emails === []) {
            return new RedirectResponse('/admin/blog/subscribers?notice=empty-import');
        }

        $site = $this->sites->getOrCreate();
        $count = 0;

        foreach ($emails as $email) {
            $existing = $this->subscribers->byEmail($email, $site);
            if ($existing instanceof PublicationSubscriberEntity) {
                $existing->activateImported();
                $existing->setSource('admin_import');
                $this->subscribers->add($existing);
                $count++;
                continue;
            }

            $subscriber = new PublicationSubscriberEntity($site, $email);
            $subscriber->activateImported();
            $subscriber->setSource('admin_import');
            $this->subscribers->add($subscriber);
            $count++;
        }

        $this->subscribers->flush();

        return new RedirectResponse('/admin/blog/subscribers?notice=imported-' . $count);
    }

    private function extractEmails(ServerRequestInterface $request, array $payload): array
    {
        $emails = [];

        $upload = $request->getUploadedFiles()['csv_file'] ?? null;
        if ($upload instanceof UploadedFileInterface && $upload->getSize() > 0) {
            $content = (string) $upload->getStream();
            $emails = array_merge($emails, $this->parseCsv($content));
        }

        if (!empty($payload['csv_content'])) {
            $emails = array_merge($emails, $this->parseCsv((string) $payload['csv_content']));
        }

        $emails = array_map(static fn(string $email) => mb_strtolower(trim($email)), $emails);
        $emails = array_filter($emails, static fn(string $email) => filter_var($email, FILTER_VALIDATE_EMAIL));

        return array_values(array_unique($emails));
    }

    private function parseCsv(string $content): array
    {
        $emails = [];
        $lines = preg_split("/\r\n|\n|\r/", trim($content)) ?: [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $columns = str_getcsv($line);
            foreach ($columns as $column) {
                $value = trim($column);
                if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = $value;
                }
            }
        }

        return $emails;
    }
}
