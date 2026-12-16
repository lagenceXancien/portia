<?php

declare(strict_types=1);

namespace Composio\Application;

use DomainException;

/**
 * Raised when a Composio toolkit has neither an administrator-configured auth
 * configuration nor a Composio-managed OAuth configuration that can be created
 * automatically on demand.
 */
final class ComposioAuthConfigRequiredException extends DomainException
{
}
