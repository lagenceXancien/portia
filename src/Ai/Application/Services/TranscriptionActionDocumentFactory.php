<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionActionDocumentFactory
{
    public function __construct(
        private EditorDocumentFormatter $formatter,
        private TranscriptionActionDocumentIdentity $identity,
        private TranscriptionActionPromptBuilder $prompts,
    ) {
    }

    public function create(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        WorkspaceEntity $workspace,
        UserEntity $user,
        TranscriptionGenerationResult $generation,
    ): DocumentEntity {
        $document = new DocumentEntity(
            $workspace,
            $user,
            $generation->model,
            new Title($this->prompts->title($transcription, $action)),
            requestParams: $this->requestParams($transcription, $action),
            cost: $generation->cost
        );
        $document->setExternalId(
            $this->identity->forAction($transcription, $action, $user)
        );
        $document->setContent(new Content($generation->text));
        $document->setEditorValue(
            $this->formatter->markdownToEditorValue($generation->text)
        );
        $document
            ->addMeta('source_type', 'transcription')
            ->addMeta('source_transcription_id', (string) $transcription->getId())
            ->addMeta('source_title', (string) ($transcription->getTitle()->value ?? ''))
            ->addMeta('transcription_action', $action->value);

        return $document;
    }

    private function requestParams(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
    ): RequestParams {
        $params = new RequestParams();
        $params->source_type = 'transcription';
        $params->source_transcription_id = (string) $transcription->getId();
        $params->transcription_action = $action->value;

        return $params;
    }
}
