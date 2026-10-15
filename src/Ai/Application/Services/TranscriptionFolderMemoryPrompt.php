<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\TranscriptionEntity;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class TranscriptionFolderMemoryPrompt
{
    public function __construct(
        private TranscriptionContentContextBuilder $context,
        private TranscriptionWorkFolderAccessService $access,
    ) {
    }

    public function build(
        TranscriptionEntity $transcription,
        WorkFolderEntity $folder,
        UserEntity $user,
    ): string {
        $captureContext = $this->context->liveCapture($transcription);
        $template = <<<'PROMPT'
You are Avatawork's folder memory assistant.

Output contract:
- Return only clean plain text, not Markdown or HTML.
- Keep the same language as the transcription.
- Transform the raw transcript into reusable folder memory that is easy for a human to read.
- Use short plain section titles, blank lines, and dash bullets.
- Do not use Markdown symbols such as #, ##, **, _, or backticks.
- Use only facts present in the transcription and explicit folder context.
- Do not invent names, dates, commitments, owners, or numbers.
- Preserve important nuance; remove filler, repetitions, and transcription noise.
- Mention timestamps only when they help verify an important point.
- Live capture notes and markers are attention cues.
- Every factual claim must remain verifiable in the transcription.

Recommended structure:
Synthese

Points importants
- ...

Decisions
- ...

Actions ou suites possibles
- ...

Questions ouvertes
- ...

Folder context:
- Name: %s
- Type: %s
- Summary: %s
- Parent folder: %s

Transcription title: %s
Live capture context:
%s

Transcription:
<<<TRANSCRIPTION
%s
TRANSCRIPTION>>>
PROMPT;

        return trim(sprintf(
            $template,
            $folder->getName(),
            $folder->getType()->value,
            $folder->getSummary() ?: 'Not specified',
            $this->access->parentName($folder, $user),
            $transcription->getTitle()->value ?? 'Untitled transcription',
            $captureContext !== '' ? $captureContext : 'None.',
            $this->context->transcription($transcription)
        ));
    }
}
