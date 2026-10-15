<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

/** The platform's account at the collection provider is empty: retrying cannot help. */
final class WatchProviderAccountEmptyException extends WatchProviderException
{
}
