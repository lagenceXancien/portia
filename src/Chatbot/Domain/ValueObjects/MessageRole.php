<?php

declare(strict_types=1);

namespace Chatbot\Domain\ValueObjects;

use JsonSerializable;
use Override;

enum MessageRole: string implements JsonSerializable
{
    /** System or developer instructions for the model (not shown as a normal 
     * chat turn). */
    case SYSTEM = 'system';

    /** Message from the end customer using the widget; tied to a contact. */
    case CONTACT = 'contact';

    /** Reply from the AI model. */
    case ASSISTANT = 'assistant';

    /** Message from a workspace human (e.g. agent / operator), tied to a user 
     * account. */
    case USER = 'user';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
