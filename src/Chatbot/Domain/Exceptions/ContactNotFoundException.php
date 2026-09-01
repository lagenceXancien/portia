<?php

declare(strict_types=1);

namespace Chatbot\Domain\Exceptions;

use Chatbot\Domain\ValueObjects\Email;
use Chatbot\Domain\ValueObjects\ExternalId;
use Exception;
use Shared\Domain\ValueObjects\Id;
use Throwable;

class ContactNotFoundException extends Exception
{
    public function __construct(
        public readonly Id|Email|ExternalId $id,
        int $code = 0,
        ?Throwable $previous = null
    ) {

        if ($id instanceof Email) {
            $message = sprintf(
                "Contact with email <%s> doesn't exists!",
                $id->value
            );
        } elseif ($id instanceof ExternalId) {
            $message = sprintf(
                "Contact with external id <%s> doesn't exists!",
                $id->value ?? ''
            );
        } else {
            $message = sprintf(
                "Contact with id <%s> doesn't exists!",
                $id->getValue()
            );
        }

        parent::__construct($message, $code, $previous);
    }
}
