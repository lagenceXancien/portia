<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;
use Psr\Http\Message\ServerRequestInterface;

#[Path('/promptkit/templates')]
abstract class TemplateApi extends Api
{
    protected function getJsonPayload(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();

        if (is_array($parsed)) {
            return $parsed;
        }

        if (is_object($parsed)) {
            return json_decode(json_encode($parsed), true) ?: [];
        }

        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if (!str_contains($contentType, 'application/json')) {
            return [];
        }

        $body = (string) $request->getBody();
        if ($body === '') {
            return [];
        }

        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }
}
