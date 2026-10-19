<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\GenerationFeedbackSurface;
use Ai\Domain\ValueObjects\State;
use InvalidArgumentException;

final class GenerationFeedbackContextFactory
{
    public function resultType(AbstractLibraryItemEntity $item): ItemType
    {
        if (!$item->getState()->isTerminal()) {
            throw new InvalidArgumentException('Feedback is available once the generation has finished.');
        }

        return match (true) {
            $item instanceof ImageEntity => ItemType::IMAGE,
            $item instanceof VideoEntity => ItemType::VIDEO,
            $item instanceof SpeechEntity => ItemType::SPEECH,
            $item instanceof CompositionEntity => ItemType::COMPOSITION,
            default => throw new InvalidArgumentException('This result type does not support feedback.'),
        };
    }

    public function assertSurfaceSupports(
        GenerationFeedbackSurface $surface,
        ItemType $resultType,
    ): void {
        if (
            ($surface === GenerationFeedbackSurface::IMAGINE && $resultType !== ItemType::IMAGE)
            || ($surface === GenerationFeedbackSurface::VIDEO && $resultType !== ItemType::VIDEO)
        ) {
            throw new InvalidArgumentException('The feedback surface does not match this result type.');
        }
    }

    public function safeErrorCode(AbstractLibraryItemEntity $item): ?string
    {
        $storedErrorCode = $this->storedErrorCode($item);
        if ($storedErrorCode !== null) {
            return $storedErrorCode;
        }

        if ($item->getState() === State::FAILED) {
            return 'generation_failed';
        }

        return $this->hasMissingOutput($item) ? 'output_missing' : null;
    }

    private function storedErrorCode(AbstractLibraryItemEntity $item): ?string
    {
        foreach (['failure_code', 'error_code'] as $key) {
            $candidate = trim((string) $item->getMeta($key));
            if ($candidate !== '' && preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/i', $candidate)) {
                return strtolower($candidate);
            }
        }

        return null;
    }

    private function hasMissingOutput(AbstractLibraryItemEntity $item): bool
    {
        if (!$item->getState()->isSuccess()) {
            return false;
        }

        if ($item instanceof ImageEntity) {
            return $item->getOutputFile() === null;
        }

        return $item instanceof VideoEntity && $item->getOutputFile() === null;
    }
}
