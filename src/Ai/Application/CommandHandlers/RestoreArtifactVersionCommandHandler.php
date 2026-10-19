<?php

declare(strict_types=1);

namespace Ai\Application\CommandHandlers;

use Ai\Application\Commands\RestoreArtifactVersionCommand;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Exceptions\ArtifactVersionNotFoundException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;

class RestoreArtifactVersionCommandHandler
{
    public function __construct(
        private LibraryItemRepositoryInterface $repo,
    ) {}

    /**
     * Makes an earlier revision current again.
     *
     * Recorded as a new revision rather than by discarding the ones after it:
     * restoring is itself an edit, and a history that rewrites itself is worse
     * than one that only grows. Restoring the revision that is already current
     * is a no-op, because setContent() ignores unchanged content.
     *
     * @throws LibraryItemNotFoundException
     * @throws ArtifactVersionNotFoundException
     */
    public function handle(RestoreArtifactVersionCommand $cmd): ArtifactEntity
    {
        $artifact = $cmd->artifact instanceof ArtifactEntity
            ? $cmd->artifact
            : $this->repo->ofId($cmd->artifact);

        if (!$artifact instanceof ArtifactEntity) {
            throw new LibraryItemNotFoundException($cmd->artifact);
        }

        foreach ($artifact->getVersions() as $version) {
            if ($version->getVersion() === $cmd->version) {
                return $artifact->setContent($version->getContent());
            }
        }

        throw new ArtifactVersionNotFoundException($cmd->version);
    }
}
