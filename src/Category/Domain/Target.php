<?php

declare(strict_types=1);

namespace Category\Domain;

enum Target: string
{
    case PROMPTKIT = 'promptkit';
    case ASSISTANTS = 'assistants';
}
