<?php

declare(strict_types=1);

namespace AgentWork\Domain;

final class MissionException extends \RuntimeException
{
    /**
     * `detail` porte ce qu'un fournisseur a répondu en refusant. La raison reste
     * un code stable pour la logique ; le détail sert à l'exploitation.
     */
    public function __construct(public readonly string $reason, public readonly int $httpStatus = 409, public readonly ?string $detail = null)
    {
        parent::__construct($detail === null ? $reason : $reason . ': ' . $detail);
    }

    /** What a person reads (r17): the detail, or a sentence for the codes that came raw to the screen. */
    public function message(): string
    {
        if ($this->detail !== null && $this->detail !== '') { return $this->detail; }
        if (!function_exists('__')) { return $this->reason; }

        return match ($this->reason) {
            'timeline_not_found' => __('This edit no longer exists.'),
            'timeline_export_unavailable' => __('The export isn’t available on this server.'),
            'media_input_unavailable' => __('An image or a shot you chose is no longer available in this work.'),
            default => $this->reason,
        };
    }
}
