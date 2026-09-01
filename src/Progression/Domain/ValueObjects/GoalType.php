<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum GoalType: string
{
    case PROFESSIONAL_ENGLISH = 'professional_english';
    case JOB_SKILLS = 'job_skills';
    case COMMUNICATION = 'communication';
    case PROJECT_MANAGEMENT = 'project_management';
    case PRODUCTIVITY = 'productivity';
    case LEADERSHIP = 'leadership';
    case SALES = 'sales';
    case CUSTOMER_SUCCESS = 'customer_success';
    case STRATEGY = 'strategy';
}
