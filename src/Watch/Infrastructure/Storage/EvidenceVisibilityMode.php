<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Storage;

enum EvidenceVisibilityMode
{
    case EXPLICIT_PRIVATE;
    case BUCKET_POLICY;
}
