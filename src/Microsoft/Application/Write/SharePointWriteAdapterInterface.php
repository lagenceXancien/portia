<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;

interface SharePointWriteAdapterInterface
{
    public function createFolder(
        GraphSecurityContext $context,
        SharePointBindingEntity $binding,
        string $parentItemId,
        string $name,
        string $idempotencyKey,
    ): SharePointWriteResult;

    /** @param resource $stream */
    public function upload(
        GraphSecurityContext $context,
        SharePointWriteOperationEntity $operation,
        mixed $stream,
        callable $checkpoint,
    ): SharePointWriteResult;

    public function cancel(SharePointWriteOperationEntity $operation): void;
}
