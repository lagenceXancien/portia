<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

/**
 * The roles the client gave to the images (start, end, reference) cannot be
 * honoured: unknown to the card, not one per image, or a combination the
 * provider refuses. Raised before anything is reserved and before any provider
 * call, so a refused request holds no credit and sends nothing.
 *
 * The `reason` is a stable code the API turns into a translated message; the
 * exception's own message is for logs only.
 */
class InvalidFrameRolesException extends DomainException
{
    public const NOT_A_LIST = 'not_a_list';
    public const NO_ROLES = 'no_roles';
    public const UNKNOWN_ROLE = 'unknown_role';
    public const COUNT = 'count';
    public const TOO_MANY = 'too_many';
    public const END_WITHOUT_START = 'end_without_start';
    public const MIXED_WITH_REFERENCES = 'mixed_with_references';
    public const MIXED_WITH_MEDIA = 'mixed_with_media';

    /**
     * @param list<string> $allowed The roles the card lists, for UNKNOWN_ROLE.
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly array $allowed = [],
    ) {
        parent::__construct($message);
    }
}
