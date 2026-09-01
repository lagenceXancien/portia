<?php

declare(strict_types=1);

namespace Avatawork\Loops;

use Avatawork\Loops\Exceptions\EmailNotVerifiedException;
use Easy\Container\Attributes\Inject;
use User\Domain\Entities\UserEntity;

class Api
{
    public function __construct(
        private Client $client,

        #[Inject('option.loops.only_verified')]
        private bool $onlyVerified = false,

        #[Inject('option.loops.properties')]
        private array $properties = [],
    ) {}

    public function pushContact(UserEntity $user)
    {
        if ($this->onlyVerified && !$user->isEmailVerified()->value) {
            throw new EmailNotVerifiedException();
        }

        $body = [
            'email' => $user->getEmail()->value,
            'firstName' => $user->getFirstName()->value,
            'lastName' => $user->getLastName()->value,
            'userId' => (string) $user->getId(),
        ];

        if (isset($this->properties['source'])) {
            $body['source'] = $this->properties['source'];
        }

        if (isset($this->properties['subscribed'])) {
            $body['subscribed'] = (bool) $this->properties['subscribed'];
        }

        if (isset($this->properties['userGroup'])) {
            $body['userGroup'] = $this->properties['userGroup'];
        }

        if (isset($this->properties['notes'])) {
            $body['notes'] = $this->properties['notes'];
        }

        $this->client->sendRequest(
            'POST',
            '/v1/contacts/update',
            $body
        );
    }
}
