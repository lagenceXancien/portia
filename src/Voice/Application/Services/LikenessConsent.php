<?php

declare(strict_types=1);

namespace Voice\Application\Services;

use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * No real person's voice or face is cloned, swapped, lip-synced or retouched
 * without their consent, kept as proof (g01/g02, 28/09): who, when, which text
 * and which sample, in the tamper-evident security log. Refused when the proof
 * cannot be written.
 */
final class LikenessConsent
{
    /** The sentences shown next to the checkboxes (English msgids, translated in the catalogue). */
    public const TEXTS = [
        'voice' => 'This is my voice, and I consent to it being cloned, or I am an intermediary or representative for the person to whom this voice belongs, and I have received explicit written consent to clone it for their use.',
        'face' => 'This is my face or body, or I have the explicit written consent of the person shown to use their likeness this way.',
    ];
    public const VERSION = '2026-09-28';

    public function __construct(private SecurityAuditTrail $audit)
    {
    }

    public function record(UserEntity $user, WorkspaceEntity $workspace, string $kind, string $provider, string $sampleSha256): void
    {
        $this->audit->record($kind . '.likeness_consent', 'success', 'user', (string) $user->getId(), $kind . '_sample', $sampleSha256,
            (string) $workspace->getId(), ['provider' => mb_substr($provider, 0, 120), 'consent_version' => self::VERSION, 'consent_text_sha256' => hash('sha256', self::TEXTS[$kind])]);
    }
}
