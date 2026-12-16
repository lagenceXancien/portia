<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * What the admin decided about a model holds for every studio, the API and the
 * Agent alike (g01, 28/09): a model switched off in the registry, or left
 * without a tariff (it would be free), cannot generate. Only the chat checked
 * `enabled` before; fal read neither.
 */
final class ModelGate
{
    public function __construct(private ModelRegistry $registry, private CostCalculator $calculator)
    {
    }

    /** Models that work on a real person's face or body (g02): consent first. */
    public const FACE_WORKFLOWS = ['image.face-enhance', 'image.virtual-tryon', 'video.lipsync', 'video.swap', 'video.motion'];

    public function takesAFace(Model $model): bool
    {
        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] ?? [] as $entry) {
                if (($entry['key'] ?? null) === $model->value) {
                    return array_intersect($entry['config']['product']['workflows'] ?? [], self::FACE_WORKFLOWS) !== [];
                }
            }
        }
        return false;
    }

    /**
     * The first of these models the admin has switched on and priced, else the last one: a new model
     * takes over the day it is enabled (the transcription models of 26/02/2027), the old one until then.
     */
    public function firstUsable(string ...$keys): Model
    {
        foreach ($keys as $key) {
            if ($this->isUsable(new Model($key))) {
                return new Model($key);
            }
        }

        return new Model(end($keys));
    }

    public function isUsable(Model $model): bool
    {
        try {
            $this->assertUsable($model);
            return true;
        } catch (ModelNotAccessibleException) {
            return false;
        }
    }

    /** @throws ModelNotAccessibleException */
    public function assertUsable(Model $model): void
    {
        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] ?? [] as $entry) {
                if (($entry['key'] ?? null) !== $model->value) { continue; }
                if (($entry['enabled'] ?? false) !== true) {
                    throw new ModelNotAccessibleException($model, reason: 'Ce modèle est désactivé par l’administrateur de la plateforme. Choisissez un autre modèle.');
                }
                if (!$this->calculator->isPriced($model)) {
                    throw new ModelNotAccessibleException($model, reason: 'Ce modèle n’a pas encore de tarif, il n’est donc pas utilisable. Choisissez un autre modèle.');
                }
                return;
            }
        }
        // ponytail: a key outside the registry (a voice's own model, a tool) keeps its existing checks.
    }
}
