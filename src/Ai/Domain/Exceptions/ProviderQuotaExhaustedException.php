<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

/**
 * Le compte de la plateforme chez le fournisseur n'a plus de crédit
 * (OpenAI : 429 « insufficient_quota », fal : « Exhausted balance »…). Ce n'est
 * pas une limite de débit : réessayer ne change rien tant que l'administrateur
 * n'en a pas ajouté. Le message par défaut peut être montré à la personne : il
 * ne nomme pas le fournisseur (t23).
 */
final class ProviderQuotaExhaustedException extends ApiException
{
    public const MESSAGE = 'La génération est momentanément indisponible : l’équipe de la plateforme est prévenue. Rien n’a été créé ni facturé.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }
}
