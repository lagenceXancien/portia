<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Application\Services\ClientPresentationTemplateCatalog;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:id]/template', method: RequestMethod::POST)]
class ApplyClientPresentationTemplateRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ClientPresentationTemplateCatalog $templates,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'template' => 'required|string|max:80',
        ]);

        $presentation = $this->findPresentation(
            $this->presentations,
            (string) $request->getAttribute('id'),
            $request->getAttribute(WorkspaceEntity::class),
            $request->getAttribute(UserEntity::class)
        );
        $payload = (object) ($request->getParsedBody() ?: []);
        $content = $this->templates->content((string) $payload->template);
        if (!$content) {
            throw new ValidationException('Template de présentation introuvable.', 'template');
        }

        $presentation->setContent($this->appendTemplateContent($presentation->getContent(), $content));
        $this->mergeMetadata($presentation, ['template' => (string) $payload->template]);
        $this->presentations->flush();

        return new JsonResponse($this->resource($presentation, $this->comments, $this->recipients));
    }

    private function appendTemplateContent(array $currentContent, array $templateContent): array
    {
        $current = $this->normalizeContent($currentContent);
        $template = $this->normalizeContent($templateContent);

        return [
            'time' => (int) floor(microtime(true) * 1000),
            'blocks' => array_merge($current['blocks'], $template['blocks']),
            'version' => $current['version'] ?: $template['version'],
        ];
    }
}
