<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use DomainException;

final class SharePointAuthorizationRequiredException extends DomainException
{
    /**
     * @param list<'delegated'|'service'> $missing the applications Microsoft
     *  has not yet given read access to this site, so the screen can say what
     *  to ask the Microsoft administrator for
     */
    public function __construct(
        public readonly array $missing = ['delegated', 'service'],
        public readonly ?string $siteId = null,
    ) {
        parent::__construct('Required SharePoint Selected grants are not verified.');
    }
}
