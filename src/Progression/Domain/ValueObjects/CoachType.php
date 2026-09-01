<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum CoachType: string
{
    case ENGLISH = 'english';
    case SKILL = 'skill';
    case COMMUNICATION = 'communication';
    case PROJECT = 'project';
    case PRODUCTIVITY = 'productivity';
    case LEADERSHIP = 'leadership';
    case SALES = 'sales';
    case CUSTOMER_SUCCESS = 'customer_success';
    case STRATEGY = 'strategy';
}
