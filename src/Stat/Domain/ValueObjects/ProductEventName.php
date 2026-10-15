<?php

declare(strict_types=1);

namespace Stat\Domain\ValueObjects;

/**
 * The closed list of product events the analytics endpoint accepts. Anything
 * else is dropped server side, so the schema documented in
 * docs/ANALYTICS_EVENTS.md is enforced here, not merely promised.
 */
enum ProductEventName: string
{
    case MODULE_OPENED = 'module_opened';
    case MODEL_SELECTED = 'model_selected';
    case GENERATION_STARTED = 'generation_started';
    case GENERATION_COMPLETED = 'generation_completed';
    case GENERATION_FAILED = 'generation_failed';
    case HISTORY_OPENED = 'history_opened';
    case RESULT_REUSED = 'result_reused';
    case ADVANCED_OPENED = 'advanced_opened';
    case FEEDBACK_SENT = 'feedback_sent';
}
