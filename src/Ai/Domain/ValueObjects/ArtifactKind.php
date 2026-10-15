<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * What an artifact *is*, which is what decides where it is shown.
 *
 * Placement follows the kind and never the length: a long email is still an
 * email, so it still belongs in the thread where it was asked for. The card
 * clamps a tall body rather than banishing it to the panel.
 *
 * The values are deliberately things a reader would name — there is no
 * generic "short prose" case, because two prose kinds separated only by
 * weight would put the model back in the business of judging length.
 */
enum ArtifactKind: string implements JsonSerializable
{
    /** A mail being drafted for the user to send. */
    case EMAIL = 'email';

    /** A message meant to be sent somewhere else: a DM, a chat, an SMS. */
    case MESSAGE = 'message';

    /** Something to publish: a social post, a blog entry, an ad. */
    case POST = 'post';

    /** A letter, a note, a piece of correspondence that is not email. */
    case LETTER = 'letter';

    /** Long-form: a report, an article, an essay, a specification. */
    case DOCUMENT = 'document';

    /**
     * Whether the document belongs in the conversation rather than the panel.
     */
    public function isInline(): bool
    {
        return $this !== self::DOCUMENT;
    }

    /**
     * The kind a document of this format can actually be.
     *
     * Source files, web pages and graphics need the panel's width and its
     * preview toggle, so they are documents whatever the model asked for.
     */
    public static function forFormat(
        ArtifactFormat $format,
        ?self $requested
    ): self {
        if ($format !== ArtifactFormat::MARKDOWN) {
            return self::DOCUMENT;
        }

        return $requested ?? self::DOCUMENT;
    }

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
