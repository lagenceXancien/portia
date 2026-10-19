<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Content;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\ValueObjects\Language;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Names a generated item, and never costs the item itself.
 *
 * Every generation handler titled its result between producing it and saving
 * it, with nothing catching a failure. A titler that was momentarily
 * unreachable therefore threw past the line that persists the entity: the
 * image, video or voice-over had already been produced and paid for at the
 * provider, and was then discarded. The chat has always treated its title as
 * optional; this is that rule, in one place, for everything else.
 */
final class OptionalTitleGenerator
{
    public function __construct(
        private Titler $titler,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return TitleResult|null Null when no title could be produced, which
     *                          callers must treat as ordinary.
     */
    public function generate(
        WorkspaceEntity $workspace,
        Content $content,
        ?Language $fallback = null,
    ): ?TitleResult {
        try {
            return $this->titler->generate($content, $fallback);
        } catch (Throwable $error) {
            $this->logger?->warning('Generated item title could not be produced.', [
                'workspace_id' => (string) $workspace->getId(),
                'exception' => $error,
            ]);

            return null;
        }
    }
}
