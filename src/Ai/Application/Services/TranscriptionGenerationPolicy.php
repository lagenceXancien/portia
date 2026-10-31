<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\ValueObjects\Model;
use Easy\Container\Attributes\Inject;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionGenerationPolicy
{
    public function __construct(
        #[Inject('option.features.titler.model')]
        private ?string $utilityModel = null,
    ) {
    }

    /** A preferred model that the workspace was not granted gives way to the usual one. */
    public function modelFor(WorkspaceEntity $workspace, ?string $preferred = null): Model
    {
        $model = new Model($preferred ?: ($this->utilityModel ?: 'openrouter/openai/gpt-6-luna'));

        $availableCredits = $workspace->getTotalCreditCount()->value;
        if ($availableCredits !== null && (float) $availableCredits <= 0) {
            throw new InsufficientCreditsException();
        }

        if (!$workspace->isModelGranted($model)) {
            if ($preferred) {
                return $this->modelFor($workspace);
            }

            throw new ModelNotAccessibleException($model);
        }

        return $model;
    }
}
