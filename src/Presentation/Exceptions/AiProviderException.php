<?php

declare(strict_types=1);

namespace Presentation\Exceptions;

use Easy\Http\Message\StatusCode;
use Throwable;

final class AiProviderException extends HttpException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            // An empty platform account has its own sentence, written for the person: nothing made, nothing billed,
            // the team is told (t23). The six studios showed the vague one instead (13/12).
            message: $previous instanceof \Ai\Domain\Exceptions\ProviderQuotaExhaustedException
                ? $previous->getMessage()
                : __('The AI provider could not complete this request.'),
            statusCode: StatusCode::UNPROCESSABLE_ENTITY,
            previous: $previous,
            errorCode: 'ai_provider_error',
        );
    }
}
