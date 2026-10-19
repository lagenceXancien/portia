<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\CreateArtifactCommand;
use Ai\Application\Services\ChatCreationFiler;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Repositories\ArtifactRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Title;

class CreateArtifactCommandHandler
{
    public function __construct(
        private ArtifactRepositoryInterface $repo,
        private ?ChatCreationFiler $filer = null,
    ) {}

    public function handle(CreateArtifactCommand $cmd): ArtifactEntity
    {
        // Writing to an identifier that already exists is an edit, not a
        // second document — the model reuses identifiers when it means to
        // replace what it wrote earlier.
        if ($this->repo->hasIdentifier($cmd->conversation, $cmd->identifier)) {
            $artifact = $this->repo->ofIdentifier(
                $cmd->conversation,
                $cmd->identifier
            );

            $artifact
                ->setContent(new Content($cmd->content))
                ->setFormat($cmd->format)
                ->setLanguage($cmd->language);

            // Only when the model said so. setFormat has already re-normalised
            // the existing kind against the new format, and an omitted kind
            // must not undo that.
            if ($cmd->kind !== null) {
                $artifact->setKind($cmd->kind);
            }

            return $artifact;
        }

        $artifact = new ArtifactEntity(
            $cmd->workspace,
            $cmd->user,
            $cmd->conversation->getModel(),
            $cmd->identifier,
            new Title($cmd->title),
            $cmd->format,
            new Content($cmd->content),
            $cmd->kind,
            $cmd->language,
            $cmd->conversation,
        );

        $this->repo->add($artifact);
        $this->filer?->file($cmd->conversation, $artifact, $cmd->user);

        return $artifact;
    }
}
