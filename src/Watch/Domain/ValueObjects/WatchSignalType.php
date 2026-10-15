<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

/**
 * What the document reports. A watch exists to surface changes, so everything
 * that merely explains — a definition, a tutorial, a history reminder — is
 * BACKGROUND and never reaches the reader.
 */
enum WatchSignalType: string
{
    case ANNOUNCEMENT = 'announcement';
    case DECISION = 'decision';
    case PUBLICATION = 'publication';
    case INCIDENT = 'incident';
    case FIGURE = 'figure';
    case BACKGROUND = 'background';
}
