<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

/**
 * The roles the client gave to the images (start, end, reference) cannot be
 * honoured: unknown to the card, not one per image, or a combination the
 * provider refuses. Raised before anything is reserved and before any provider
 * call, so a refused request holds no credit and sends nothing.
 */
class InvalidFrameRolesException extends DomainException
{
}
