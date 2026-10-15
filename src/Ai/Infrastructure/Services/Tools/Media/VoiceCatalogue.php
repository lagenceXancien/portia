<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools\Media;

use Ai\Domain\ValueObjects\Visibility;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Throwable;
use User\Domain\Entities\UserEntity;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\ValueObjects\LanguageCode;
use Voice\Domain\ValueObjects\SortParameter;
use Voice\Domain\ValueObjects\Tone;
use Voice\Domain\ValueObjects\Status;
use Voice\Domain\VoiceRepositoyInterface;
use Shared\Domain\ValueObjects\SortDirection;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The voices a workspace can speak with, named for the model to choose from.
 *
 * Voices cannot be a schema enum the way models are: a workspace with cloned
 * voices has hundreds of them, the list differs per workspace, and the schema
 * is built once for everyone. So they go into the instructions instead, where
 * the set can be the caller's own -- and are capped, because this text rides
 * on every request for the life of the conversation.
 */
final class VoiceCatalogue
{
    /** Enough to choose from without crowding out the rest of the prompt. */
    private const LIMIT = 12;

    /** Past this a voice is summarised rather than spelled out -- see languages(). */
    private const LANGUAGES_LISTED = 3;

    public const REF_PREFIX = 'voice_';

    public function __construct(
        private VoiceRepositoyInterface $voices,
    ) {}

    /**
     * The voices this workspace may use, best-positioned first.
     *
     * Filtered to models the plan grants: offering a voice the workspace
     * cannot run only produces a failed call and a confused reply.
     *
     * @return list<VoiceEntity>
     */
    public function list(
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): array {
        $repo = $this->voices
            ->filterByAccess($user, $workspace)
            ->filterByStatus(Status::ACTIVE)
            ->sort(SortDirection::ASC, SortParameter::POSITION)
            // Asked for generously and then narrowed: the plan's model grants
            // are not something the repository can filter on, so some of what
            // comes back is discarded below.
            ->setMaxResults(new MaxResults(self::LIMIT * 4));

        $out = [];

        foreach ($repo as $voice) {
            if (!$workspace->isModelGranted($voice->getModel())) {
                continue;
            }

            $out[] = $voice;

            if (count($out) >= self::LIMIT) {
                break;
            }
        }

        return $out;
    }

    /**
     * Resolve what the model wrote back to a voice.
     *
     * Tolerant about spelling -- models drop the prefix, paste a whole id, or
     * name the voice instead of referencing it -- and strict about identity.
     * A near miss falls through to the default rather than to whichever voice
     * happens to sort first, which is how asking for one voice used to return
     * another.
     */
    public function resolve(
        UserEntity $user,
        WorkspaceEntity $workspace,
        ?string $ref,
    ): ?VoiceEntity {
        $voices = $this->list($user, $workspace);

        if ($voices === []) {
            return null;
        }

        $needle = strtolower(trim((string) $ref));
        $needle = str_starts_with($needle, self::REF_PREFIX)
            ? substr($needle, strlen(self::REF_PREFIX))
            : $needle;

        if ($needle === '') {
            return $voices[0];
        }

        // Named rather than referenced. Tried first: a model that writes
        // "Davis" means Davis, and a name is the one thing here a human
        // reading the conversation can check.
        foreach ($voices as $voice) {
            if (strtolower($voice->getName()->value) === $needle) {
                return $voice;
            }
        }

        foreach ($voices as $voice) {
            $id = $voice->getId()->getValue()->toString();

            if (RefToken::matches($id, $needle)) {
                return $voice;
            }
        }

        // Beyond the twelve. The picker offers the whole library, so a voice
        // chosen there is named by its id and will not be in this list -- and
        // reading the user's chosen voice in a different one is precisely the
        // failure this is all here to stop.
        $found = $this->find($user, $workspace, $needle);

        return $found ?? $voices[0];
    }

    /**
     * One voice by its full id, or null when this workspace may not use it.
     *
     * The picker offers far more than the twelve {@see list()} caps at, so a
     * pick cannot be resolved against that list. It arrives as a whole id
     * instead of a reference, which makes this a lookup rather than a scan --
     * and makes the checks below the only thing standing between a posted id
     * and a voice the plan does not grant, so they mirror the repository's own
     * filterByAccess and filterByStatus rather than trusting the client.
     */
    public function find(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $id,
    ): ?VoiceEntity {
        try {
            $voice = $this->voices->ofId(new Id(trim($id)));
        } catch (Throwable) {
            // A malformed id and an unknown one are the same answer here.
            return null;
        }

        if ($voice->getStatus() !== Status::ACTIVE) {
            return null;
        }

        if (!$workspace->isModelGranted($voice->getModel())) {
            return null;
        }

        return $this->isVisibleTo($voice, $user, $workspace) ? $voice : null;
    }

    /** The access rule of VoiceRepository::filterByAccess(), applied to one row. */
    private function isVisibleTo(
        VoiceEntity $voice,
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): bool {
        $sameWorkspace = $voice->getWorkspace()?->getId()->getValue()->toString()
            === $workspace->getId()->getValue()->toString();

        return match ($voice->getVisibility()) {
            Visibility::PUBLIC => true,
            Visibility::WORKSPACE => $sameWorkspace,
            Visibility::PRIVATE => $sameWorkspace
                && $voice->getUser()?->getId()->getValue()->toString()
                    === $user->getId()->getValue()->toString(),
        };
    }

    /** The catalogue as the model reads it, or null when there is nothing to offer. */
    public function render(
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): ?string {
        $voices = $this->list($user, $workspace);

        if ($voices === []) {
            return null;
        }

        $lines = [];

        foreach ($voices as $voice) {
            $lines[] = '- ' . self::ref($voice) . ' — ' . $this->describe($voice);
        }

        return "VOICES AVAILABLE\n" . implode("\n", $lines);
    }

    public static function ref(VoiceEntity $voice): string
    {
        return self::REF_PREFIX
            . RefToken::of($voice->getId()->getValue()->toString());
    }

    /** Name first, then what it speaks, then how it sounds. */
    private function describe(VoiceEntity $voice): string
    {
        $traits = array_filter([
            $this->languages($voice),
            $voice->getGender()?->value,
            $voice->getAccent()?->value,
            $voice->getAge()?->value,
            ...array_map(
                fn(Tone $tone): string => $tone->value,
                array_slice($voice->getTones(), 0, 2)
            ),
        ]);

        return $voice->getName()->value
            . ($traits ? ' (' . implode(', ', $traits) . ')' : '');
    }

    /**
     * What the voice speaks, in the fewest words that stay true.
     *
     * The decisive trait, and the one the catalogue used to omit entirely --
     * which is how an English-only voice came to be offered for Turkish text.
     * Narrow voices can be listed outright; the multilingual ones carry ninety
     * locales each and would swamp a prompt that rides on every request, so
     * they are named as what they are and left to be queried properly.
     */
    private function languages(VoiceEntity $voice): ?string
    {
        $codes = array_map(
            fn(LanguageCode $code): string => $code->value,
            $voice->getSupportedLanguages()
        );

        if ($codes === []) {
            return null;
        }

        return count($codes) <= self::LANGUAGES_LISTED
            ? implode('/', $codes)
            : $codes[0] . ' +' . (count($codes) - 1) . ' more';
    }
}
