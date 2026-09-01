<?php

declare(strict_types=1);

namespace Chatbot\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

#[ORM\Embeddable]
class SecretKey implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: "secret_key", nullable: true)]
    public readonly string $value;

    public function __construct(?string $value = null)
    {
        if (!$value) {
            $value = bin2hex(random_bytes(32));
        }

        // $this->mask = substr($key, 0, 4) . str_repeat('*', 24) . substr($key, -4);
        $this->value = $value;
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
