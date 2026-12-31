<?php

declare(strict_types=1);

namespace Ai\Domain\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use DateTimeInterface;
use File\Domain\Entities\AbstractFileEntity;
use Normalizer;
use User\Domain\Entities\UserEntity;

/**
 * The name a downloaded image or video carries: « Projet_titre_2026-11-11_2.png ».
 *
 * One rule for every button and for the download route. Only PATTERN says how
 * the parts are laid out; a part that is empty drops out with its separator.
 *
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) a cover and a hidden folder only change one part of the name
 * @SuppressWarnings(PHPMD.StaticAccess) Normalizer is PHP's own
 */
final class MediaFilename
{
    /** The single place the layout lives. */
    public const PATTERN = '{project}_{title}_{date}_{rank}';

    private const MAX_BYTES = 120;
    private const MAX_PROJECT_BYTES = 40;
    private const PROMPT_WORDS = 6;
    private const RESERVED = '/^(con|prn|aux|nul|com[0-9]|lpt[0-9])$/i';

    /**
     * @param ?int $rank Position in the batch, from 1; null when there is no batch.
     * @param ?UserEntity $viewer Who the name is for. The project part
     *   (a workspace or folder name) is only shown to the workspace's own
     *   people: a creation read across workspaces does not tell whose it is.
     * @param bool $folderVisible Whether the viewer may open the item's work
     *   folder: a creation shared on its own does not name the folder it is in.
     * @param bool $cover The creation's cover image rather than its output:
     *   « cover » stands where a rank would (#718).
     */
    public static function forItem(
        AbstractLibraryItemEntity $item,
        AbstractFileEntity $file,
        ?int $rank = null,
        ?UserEntity $viewer = null,
        bool $folderVisible = false,
        bool $cover = false,
    ): string {
        // An account left without a workspace (SET NULL) reads as a stranger.
        $inWorkspace = $viewer?->getCurrentWorkspace()?->getId()->equals($item->getWorkspace()->getId()) === true;

        $project = '';
        if ($inWorkspace) {
            $folder = $folderVisible ? $item->getWorkFolder() : null;
            $project = $folder !== null && trim($folder->getName()) !== ''
                ? $folder->getName()
                : (string) $item->getWorkspace()->getName()->value;
        }

        // A locked template withholds its prompt from everyone: it is never a name.
        $prompt = $item->isRecipeWithheld() ? null : $item->getRequestParams()->prompt ?? null;

        return self::build(
            $project,
            $item->getTitle()->value,
            is_string($prompt) ? $prompt : null,
            $item->getCreatedAt(),
            $rank,
            $file->getExtension(),
            match (true) {
                $item instanceof ImageEntity => 'image',
                $item instanceof VideoEntity => 'video',
                default => 'media',
            },
            $cover,
        );
    }

    /**
     * @param string $kind image|video|media: the extension and the word used
     *   when a creation has neither a title nor a usable prompt.
     * @param bool $cover A cover image: « cover » in the rank's place.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity) one rule read from top to bottom
     */
    public static function build(
        string $project,
        ?string $title,
        ?string $prompt,
        DateTimeInterface $date,
        ?int $rank,
        string $extension,
        string $kind,
        bool $cover = false,
    ): string {
        $extension = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $extension));
        if ($extension === '') {
            $extension = $cover ? 'png' : (['image' => 'png', 'video' => 'mp4'][$kind] ?? 'bin');
        }

        $project = self::segment($project);
        $slug = self::segment((string) $title);
        if ($slug === '' && $prompt !== null) {
            $slug = self::segment(implode(' ', array_slice(
                preg_split('/\s+/u', trim($prompt), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                0,
                self::PROMPT_WORDS,
            )));
        }
        if ($slug === '') {
            $slug = $kind;
        }

        $project = self::cut($project, self::MAX_PROJECT_BYTES);
        $slot = $cover ? 'cover' : ($rank !== null && $rank > 0 ? (string) $rank : '');
        $fixed = self::layout($project, '', $date, $slot);
        // What is left once project, date, rank and extension have their share.
        $room = self::MAX_BYTES - strlen($fixed) - strlen($extension) - 2; // the dot, the title's separator
        $slug = self::cut($slug, max(10, $room));

        return self::safe(self::layout($project, $slug, $date, $slot) . '.' . $extension);
    }

    /**
     * A name that every file system accepts: no forbidden character, control
     * character, trailing dot or space, no reserved Windows name, never empty.
     */
    public static function safe(string $name): string
    {
        $name = (string) Normalizer::normalize($name, Normalizer::FORM_C);
        $name = (string) preg_replace('/[<>:"\/\\\\|?*\x00-\x1f\x7f]|[\p{Cc}\p{Cf}\p{Cs}\p{So}]/u', '', $name);
        $name = rtrim($name, '. ');

        $dot = strpos($name, '.');
        $base = $dot === false ? $name : substr($name, 0, $dot);
        if ($base === '' || preg_match(self::RESERVED, $base) === 1) {
            $name = '_' . $name;
        }

        return $name === '_' ? 'download' : $name;
    }

    private static function layout(string $project, string $slug, DateTimeInterface $date, string $rank): string
    {
        $name = strtr(self::PATTERN, [
            '{project}' => $project,
            '{title}' => $slug,
            '{date}' => $date->format('Y-m-d'),
            '{rank}' => $rank,
        ]);

        return trim((string) preg_replace('/_{2,}/', '_', $name), '_');
    }

    /** One part of the name: single words joined by hyphens, nothing a file system refuses. */
    private static function segment(string $text): string
    {
        $text = (string) Normalizer::normalize($text, Normalizer::FORM_C);
        $text = (string) preg_replace('/[<>:"\/\\\\|?*]|[\p{Cc}\p{Cf}\p{Cs}\p{So}]/u', ' ', $text);
        $text = (string) preg_replace('/[\s_]+/u', '-', trim($text));
        $text = (string) preg_replace('/-{2,}/', '-', $text);

        return trim($text, "-. ");
    }

    /** At most $bytes bytes, never through a multi-byte character, no dangling separator. */
    private static function cut(string $text, int $bytes): string
    {
        return trim(mb_strcut($text, 0, $bytes, 'UTF-8'), "-. ");
    }
}
