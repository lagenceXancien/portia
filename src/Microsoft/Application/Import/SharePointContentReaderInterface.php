<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointBindingEntity;

interface SharePointContentReaderInterface
{
    public function download(
        GraphSecurityContext $context,
        SharePointBindingEntity $binding,
        string $itemId,
        ?string $expectedEtag,
        int $maxBytes,
    ): SharePointContentDownload;
}
