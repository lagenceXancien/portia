<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

/**
 * A request the platform's content rules forbid (g02, 28/09): refused before any
 * provider sees it. The message may be shown to the person; it never repeats the request.
 */
final class ContentRefusedException extends \RuntimeException
{
    /** @param list<string> $categories */
    public function __construct(public readonly array $categories = [], ?string $message = null)
    {
        parent::__construct($message ?? 'Cette demande n’est pas autorisée sur la plateforme : elle enfreint les règles de contenu. Reformulez-la.');
    }
}
