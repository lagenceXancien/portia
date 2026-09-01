<?php

declare(strict_types=1);

namespace Publication\Domain\ValueObjects;

enum DeliveryMode: string
{
    case WEB = 'web';
    case WEB_EMAIL = 'web_email';
}
