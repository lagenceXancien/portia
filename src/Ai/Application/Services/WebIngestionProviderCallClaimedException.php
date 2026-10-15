<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use RuntimeException;

/**
 * A retry observed an operation whose provider egress is already owned by
 * another worker. It is retryable and must never turn the durable job failed.
 */
final class WebIngestionProviderCallClaimedException extends RuntimeException
{
}
