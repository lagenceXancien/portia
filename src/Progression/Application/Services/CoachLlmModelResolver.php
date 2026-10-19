<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * Resolves the LLM used by the Coach content generators.
 *
 * Priority:
 * 1. The purpose-specific admin option, when set.
 * 2. The `option.progression.model` fallback admin option, when set.
 * 3. The first enabled fast/cheap LLM from the model registry.
 * 4. Any other enabled general-purpose LLM from the registry.
 *
 * Search-oriented models (sonar, deep-research) are avoided: they are
 * slow and unsuited to structured JSON generation.
 */
class CoachLlmModelResolver
{
    public const PURPOSE_COACHING = 'coaching';
    public const PURPOSE_PLANNER = 'planner';
    public const PURPOSE_SESSION = 'session';
    public const PURPOSE_EVALUATION = 'evaluation';
    public const PURPOSE_REMEDIATION = 'remediation';
    public const PURPOSE_MEMORY = 'memory';
    public const PURPOSE_ROLEPLAY = 'roleplay';

    private const FALLBACK_MODEL = 'openrouter/openai/gpt-6-luna';

    /** @var array<string,string> */
    private array $resolved = [];

    public function __construct(
        private ModelRegistry $registry,

        #[Inject('option.progression.model')]
        private ?string $configuredModel = null,

        #[Inject('option.progression.coaching_model')]
        private ?string $coachingModel = null,

        #[Inject('option.progression.planner_model')]
        private ?string $plannerModel = null,

        #[Inject('option.progression.session_model')]
        private ?string $sessionModel = null,

        #[Inject('option.progression.evaluation_model')]
        private ?string $evaluationModel = null,

        #[Inject('option.progression.remediation_model')]
        private ?string $remediationModel = null,

        #[Inject('option.progression.memory_model')]
        private ?string $memoryModel = null,

        #[Inject('option.progression.roleplay_model')]
        private ?string $roleplayModel = null,
    ) {
    }

    public function resolve(?string $purpose = null): string
    {
        $cacheKey = $purpose ?: 'default';

        if (isset($this->resolved[$cacheKey])) {
            return $this->resolved[$cacheKey];
        }

        $purposeModel = $this->purposeModel($purpose);
        if ($purposeModel !== null) {
            return $this->resolved[$cacheKey] = $purposeModel;
        }

        $configured = trim((string) ($this->configuredModel ?? ''));
        if ($configured !== '') {
            return $this->resolved[$cacheKey] = $configured;
        }

        $candidates = $this->enabledLlmKeys();

        if ($candidates === []) {
            return $this->resolved[$cacheKey] = self::FALLBACK_MODEL;
        }

        $general = array_values(array_filter(
            $candidates,
            static fn (string $key): bool => !preg_match('/sonar|research/i', $key)
        ));

        $pool = $general !== [] ? $general : $candidates;

        // Stable tiered pick: cheap/fast generation models first.
        foreach (['/flash|lite|nano|haiku|\bmini\b/i', '/fast/i'] as $pattern) {
            foreach ($pool as $key) {
                if (preg_match($pattern, $key)) {
                    return $this->resolved[$cacheKey] = $key;
                }
            }
        }

        return $this->resolved[$cacheKey] = $pool[0];
    }

    private function purposeModel(?string $purpose): ?string
    {
        $value = match ($purpose) {
            self::PURPOSE_COACHING => $this->coachingModel,
            self::PURPOSE_PLANNER => $this->plannerModel,
            self::PURPOSE_SESSION => $this->sessionModel,
            self::PURPOSE_EVALUATION => $this->evaluationModel,
            self::PURPOSE_REMEDIATION => $this->remediationModel,
            self::PURPOSE_MEMORY => $this->memoryModel,
            self::PURPOSE_ROLEPLAY => $this->roleplayModel,
            default => null,
        };

        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    /** @return array<int,string> */
    private function enabledLlmKeys(): array
    {
        $keys = [];
        $directory = $this->registry->getRegistry()['directory'] ?? [];

        foreach ($directory as $provider) {
            foreach ($provider['models'] ?? [] as $model) {
                if (
                    ($model['type'] ?? null) === 'llm'
                    && ($model['enabled'] ?? false) === true
                    && is_string($model['key'] ?? null)
                    && $model['key'] !== ''
                ) {
                    $keys[] = $model['key'];
                }
            }
        }

        return $keys;
    }
}
