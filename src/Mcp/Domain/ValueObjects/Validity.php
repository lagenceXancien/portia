<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

/**
 * Whether a tool can be offered to the model at all, and if not, why.
 *
 * A tool is unusable when its schema could not be made safe, or when it
 * carries header annotations the protocol says a client must reject. Such a
 * tool is still listed to the user, so the count matches what the server
 * says it has -- but a reason exists exactly when it is invalid, which is
 * why the two columns travel together.
 */
#[ORM\Embeddable]
class Validity implements JsonSerializable
{
    #[ORM\Column(type: Types::BOOLEAN, name: 'is_valid')]
    public readonly bool $isValid;

    #[ORM\Column(type: Types::STRING, name: 'invalid_reason', length: 255, nullable: true)]
    public readonly ?string $reason;

    private function __construct(bool $isValid, ?string $reason)
    {
        $this->isValid = $isValid;
        $this->reason = $reason;
    }

    public static function valid(): self
    {
        return new self(true, null);
    }

    public static function invalid(string $reason): self
    {
        $reason = mb_substr(trim($reason), 0, 255);

        return new self(false, $reason === '' ? 'Unusable tool definition.' : $reason);
    }

    /** @return array{valid:bool,reason:string|null} */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['valid' => $this->isValid, 'reason' => $this->reason];
    }
}
