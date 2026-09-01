<?php

namespace Dataset\Domain\ValueObjects;

enum Scope: string
{
    // Only data units created by the user
    case PRIVATE = 'private';

        // Only data units created by the team members but not user itself
    case TEAM = 'team';

        // All data units accessible to the user
    case ACCESSIBLE = 'accessible';
}
