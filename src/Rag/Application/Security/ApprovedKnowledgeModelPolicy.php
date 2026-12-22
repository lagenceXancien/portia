<?php

declare(strict_types=1);

namespace Rag\Application\Security;

use Ai\Domain\ValueObjects\Model;

/** Keeps internal documents away from models that were not explicitly approved. */
final readonly class ApprovedKnowledgeModelPolicy
{
    /** On a conversation whose answers were given the text of a project's documents. */
    public const DOCUMENTS_READ_META = 'internal_documents_read';

    public function allows(Model $model): bool
    {
        $configured = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('INTERNAL_KNOWLEDGE_MODELS', '')),
        )));
        if ($configured === []) {
            $environment = strtolower(trim((string) env('ENVIRONMENT', 'production')));
            // The installer uses "prod"; deployments may use "production".
            // An omitted allowlist is only acceptable in explicit local/test environments.
            return in_array($environment, ['dev', 'development', 'local', 'test', 'testing'], true);
        }

        return $model->value !== null && in_array($model->value, $configured, true);
    }
}
