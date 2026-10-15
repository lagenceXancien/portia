<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

final class GraphUnknownOutcomeException extends GraphClientException
{
    public function __construct()
    {
        parent::__construct(
            'UNKNOWN_OUTCOME',
            'The Microsoft operation outcome is unknown and requires reconciliation.',
        );
    }
}
