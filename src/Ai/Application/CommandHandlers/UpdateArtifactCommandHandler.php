<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\UpdateArtifactCommand;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Exceptions\ArtifactEditFailedException;
use Ai\Domain\Exceptions\ArtifactNotFoundException;
use Ai\Domain\Repositories\ArtifactRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Title;

class UpdateArtifactCommandHandler
{
    public function __construct(
        private ArtifactRepositoryInterface $repo,
    ) {}

    /**
     * @throws ArtifactNotFoundException
     * @throws ArtifactEditFailedException
     */
    public function handle(UpdateArtifactCommand $cmd): ArtifactEntity
    {
        $artifact = $this->repo->ofIdentifier(
            $cmd->conversation,
            $cmd->identifier
        );

        if ($cmd->title !== null) {
            $artifact->setTitle(new Title($cmd->title));
        }

        // A revision only relocates a document when the model explicitly
        // reclassifies it; an omitted kind leaves it where the reader last
        // saw it.
        if ($cmd->kind !== null) {
            $artifact->setKind($cmd->kind);
        }

        if ($cmd->edits) {
            $artifact->setContent(new Content(self::applyEdits(
                $artifact->getContent()->value ?? '',
                $cmd->edits
            )));

            return $artifact;
        }

        if ($cmd->content !== null) {
            $artifact->setContent(new Content($cmd->content));
        }

        return $artifact;
    }

    /**
     * @param list<array{old_string:string,new_string:string}> $edits
     * @throws ArtifactEditFailedException
     */
    public static function applyEdits(string $content, array $edits): string
    {
        foreach ($edits as $index => $edit) {
            $old = (string) ($edit['old_string'] ?? '');
            $new = (string) ($edit['new_string'] ?? '');

            if ($old === '') {
                throw new ArtifactEditFailedException(sprintf(
                    'Edit %d has an empty old_string. Provide the exact text '
                        . 'to replace.',
                    $index + 1
                ));
            }

            $occurrences = substr_count($content, $old);

            if ($occurrences === 0) {
                throw new ArtifactEditFailedException(sprintf(
                    'Edit %d did not match: the text to replace was not found '
                        . 'in the document. Read the artifact and retry with '
                        . 'text copied from it verbatim.',
                    $index + 1
                ));
            }

            if ($occurrences > 1) {
                throw new ArtifactEditFailedException(sprintf(
                    'Edit %d is ambiguous: the text to replace appears %d '
                        . 'times. Retry with a longer snippet that occurs '
                        . 'exactly once.',
                    $index + 1,
                    $occurrences
                ));
            }

            $content = str_replace($old, $new, $content);
        }

        return $content;
    }
}
