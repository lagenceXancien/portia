<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Ai\Domain\Transcription\GenerateTranscriptionResponse;
use Ai\Domain\Transcription\TranscriptionServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Transcription;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use Psr\Http\Message\StreamInterface;
use Traversable;

/**
 * Transcription déterministe, réservée à la suite de recette authentifiée.
 *
 * Le banc n'a pas de fournisseur de transcription : sans elle, une demande
 * dictée ne pourrait pas être exercée du tout. Son enregistrement est gardé
 * par l'environnement de test et un drapeau explicite dans
 * AiModuleBootstrapper, comme le service de messages voisin.
 */
final class DeterministicReleaseTranscriptionService implements
    TranscriptionServiceInterface
{
    public const MODEL = 'whisper-1';
    public const TEXT = 'Fais le point sur cette demande dictée.';

    #[Override]
    public function supportsModel(Model $model): bool
    {
        return $model->value === self::MODEL;
    }

    #[Override]
    public function getSupportedModels(): Traversable
    {
        yield new Model(self::MODEL);
    }

    #[Override]
    public function generateTranscription(
        Model $model,
        StreamInterface $file,
        array $params = []
    ): GenerateTranscriptionResponse {
        unset($model, $file, $params);

        return new GenerateTranscriptionResponse(
            new CreditCount(0),
            new Transcription(self::TEXT, 'fr', 1.0)
        );
    }
}
