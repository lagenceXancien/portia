<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Blog;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Publication\Application\Services\PublicationCoverImageUploader;
use Publication\Application\Services\PublicationPostEditor;
use Publication\Application\Services\PublicationSiteManager;
use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\ValueObjects\PostType;
use Shared\Domain\ValueObjects\Id;

#[Route(path: '/posts', method: RequestMethod::POST)]
#[Route(path: '/posts/[uuid:id]', method: RequestMethod::POST)]
class SaveBlogPostAction extends BlogAdminAction implements RequestHandlerInterface
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationPostRepositoryInterface $posts,
        private PublicationPostEditor $editor,
        private PublicationCoverImageUploader $coverUploader,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = (array) ($request->getParsedBody() ?? []);
        $id = $request->getAttribute('id');

        if (trim((string) ($payload['title'] ?? '')) === '') {
            $path = $id
                ? '/admin/blog/posts/' . $id
                : '/admin/blog/posts/new';
            return new RedirectResponse($path . '?notice=missing-title');
        }

        if ($id) {
            $post = $this->posts->ofId(new Id((string) $id));
        } else {
            $post = new PublicationPostEntity($this->sites->getOrCreate(), '', PostType::ARTICLE);
        }

        /** @var UploadedFileInterface|null $cover */
        $cover = $request->getUploadedFiles()['cover_image'] ?? null;
        if ($cover instanceof UploadedFileInterface && $cover->getError() !== UPLOAD_ERR_NO_FILE) {
            try {
                $payload['cover_image_path'] = $this->coverUploader->upload($cover);
            } catch (\RuntimeException) {
                $path = $id ? '/admin/blog/posts/' . $id : '/admin/blog/posts/new';
                return new RedirectResponse(
                    $path . '?notice=invalid-cover-image'
                );
            }
        }

        $this->editor->apply($post, $payload);
        $this->posts->add($post)->flush();

        return new RedirectResponse('/admin/blog/posts/' . $post->getId() . '?notice=saved');
    }
}
