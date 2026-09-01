<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

enum UploadKind: string
{
    case CHAT = 'chat';
    case SOURCE = 'source';
    case AUDIO = 'audio';
    case AVATAR = 'avatar';
}
