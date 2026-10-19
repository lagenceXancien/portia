<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use Easy\Container\Attributes\Inject;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The Studios an Agent's work and its edit editor make takes with (t24, 01/10): open only where the
 * platform and the workspace's plan open them, as their own pages are -- the same rule as ChatFeatureGate.
 * The models a plan grants are checked apart, by the Studios' own commands.
 */
final class StudioFeatures
{
    /** What a take is, and the Studio that makes it, as the platform options and the plans name it. */
    public const STUDIO = ['video' => 'video', 'image' => 'imagine', 'composition' => 'composer', 'transcription' => 'transcriber'];

    public function __construct(#[Inject('option.features')] private mixed $options = null)
    {
    }

    public function allows(WorkspaceEntity $workspace, string $kind): bool
    {
        $studio = self::STUDIO[$kind] ?? null;
        if ($studio === null || !($this->options[$studio]['is_enabled'] ?? false)) { return false; }

        return (bool) ($workspace->getSubscription()?->getPlan()->getConfig()->{$studio}->isEnabled ?? false);
    }

    public function assert(WorkspaceEntity $workspace, string $kind): void
    {
        if ($this->allows($workspace, $kind)) { return; }
        throw new MissionException('studio_not_in_plan', 403, match ($kind) {
            'image' => __('The Image Studio isn’t included in this workspace’s plan.'),
            'composition' => __('Music isn’t included in this workspace’s plan.'),
            'transcription' => __('Transcription isn’t included in this workspace’s plan.'),
            default => __('The Video Studio isn’t included in this workspace’s plan.'),
        });
    }
}
