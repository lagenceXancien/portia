<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools\Media;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Entities\VideoEntity;
use Voice\Domain\Entities\VoiceEntity;

/**
 * The JSON a media tool hands back, which is read twice by different readers.
 *
 * The card in the conversation is rendered from it, and the model is fed the
 * same string as the tool call's output -- so it has to describe the result
 * precisely enough to draw, and read plainly enough to act on. Canvas settled
 * on this shape first; see CanvasCreate::call().
 *
 * Two things are deliberately absent. The blur hash, because it is noise in
 * the model's context and the card gets it from the message's items on reload.
 * And any instruction to show the URL: the media is already on screen, and a
 * model that prints the link a second time makes the reply worse.
 */
final class MediaResult
{
    public static function forImage(
        ImageEntity $image,
        string $ref,
        array $usedRefs = [],
        bool $modelSubstituted = false,
    ): string {
        $output = $image->getOutputFile();
        $state = $image->getState();

        $payload = [
            'success' => true,
            'kind' => 'image',
            'id' => (string) $image->getId()->getValue(),
            'ref' => $ref,
            'state' => $state->isSuccess()
                ? 'completed'
                : ($state->isTerminal() ? 'failed' : 'processing'),
            'model' => $image->getModel()->value,
            'title' => $image->getTitle()->value,
            'prompt' => $image->getRequestParams()->prompt ?? null,
            'url' => $output?->getUrl()->value,
            'width' => $output?->getWidth()->value,
            'height' => $output?->getHeight()->value,
        ];

        if ($usedRefs !== []) {
            $payload['used_images'] = array_values($usedRefs);
        }

        if ($modelSubstituted) {
            $payload['model_substituted'] = true;
            $payload['message'] = 'The model you asked for is not available on '
                . 'this plan, so ' . $image->getModel()->value . ' was used '
                . 'instead. Mention the substitution in one short clause.';

            return self::encode($payload);
        }

        $payload['message'] = $output
            ? 'The image is shown in the conversation, under your reply. Say '
            . 'in one line what you made. Do not restate the prompt, describe '
            . 'the image at length, or print its URL.'
            : 'The image is still being generated and will appear in the '
            . 'conversation on its own when it is ready. Say that it is on '
            . 'the way, in one line. Do not offer a link and do not promise '
            . 'to check back.';

        return self::encode($payload);
    }

    public static function forVideo(
        VideoEntity $video,
        string $ref,
        array $usedRefs = [],
        bool $modelSubstituted = false,
    ): string {
        $output = $video->getOutputFile();
        $state = $video->getState();

        $payload = [
            'success' => true,
            'kind' => 'video',
            'id' => (string) $video->getId()->getValue(),
            'ref' => $ref,
            'state' => $state->isSuccess()
                ? 'completed'
                : ($state->isTerminal() ? 'failed' : 'processing'),
            'model' => $video->getModel()->value,
            'title' => $video->getTitle()->value,
            'prompt' => $video->getRequestParams()->prompt ?? null,
            'url' => $output?->getUrl()->value,
        ];

        if ($usedRefs !== []) {
            $payload['used_images'] = array_values($usedRefs);
        }

        if ($modelSubstituted) {
            $payload['model_substituted'] = true;
        }

        $payload['message'] = $output
            ? 'The video is shown in the conversation, under your reply. Say '
            . 'in one line what you made.'
            : 'The video is being generated and will appear in the '
            . 'conversation on its own when it is ready. Video takes a few '
            . 'minutes. Say that it is on the way, in one line. Do not offer '
            . 'a link and do not promise to check back.';

        return self::encode($payload);
    }

    public static function forSpeech(
        SpeechEntity $speech,
        VoiceEntity $voice,
    ): string {
        $output = $speech->getOutputFile();

        return self::encode([
            'success' => true,
            'kind' => 'speech',
            'id' => (string) $speech->getId()->getValue(),
            'state' => 'completed',
            'title' => $speech->getTitle()->value,
            'voice' => $voice->getName()->value,
            'model' => $voice->getModel()->value,
            'url' => $output->getUrl()->value,
            'message' => 'The audio is in the conversation, under your reply, '
                . 'with a player. Say in one line what you read and in whose '
                . 'voice. Do not print the text again -- it was just spoken -- '
                . 'and do not offer a link.',
        ]);
    }

    /** A music or a sound effect (e12), heard in the conversation as a voice-over is. */
    public static function forComposition(\Ai\Domain\Entities\CompositionEntity $composition, string $kind): string
    {
        return self::encode([
            'success' => true,
            'kind' => 'music',
            'sound' => $kind,
            'id' => (string) $composition->getId()->getValue(),
            'state' => 'completed',
            'title' => $composition->getTitle()->value,
            'model' => $composition->getModel()->value,
            'url' => $composition->getOutputFile()->getUrl()->value,
            'message' => 'The audio is in the conversation, under your reply, with a player. Say in one line '
                . 'what you made. Do not offer a link.',
        ]);
    }

    public static function forTranscription(
        TranscriptionEntity $transcription,
        int $maxChars,
    ): string {
        $text = $transcription->getContent()->text;
        $truncated = mb_strlen($text) > $maxChars;

        return self::encode([
            'success' => true,
            'kind' => 'transcription',
            'id' => (string) $transcription->getId()->getValue(),
            'state' => 'completed',
            'title' => $transcription->getTitle()->value,
            'model' => $transcription->getModel()->value,
            'language' => $transcription->getContent()->language,
            'duration' => $transcription->getContent()->duration,

            // The transcript itself, because it is almost always what the
            // user wants to talk about next -- see the note on
            // Transcribe::MAX_TRANSCRIPT_CHARS.
            'text' => $truncated
                ? mb_substr($text, 0, $maxChars)
                : $text,

            'truncated' => $truncated ?: null,

            'message' => 'The transcript is in the conversation, under your '
                . 'reply, where the user can read it. Answer from the text '
                . 'above; do not reprint it.'
                . ($truncated
                    ? ' It was long, so only the beginning is shown to you.'
                    : ''),
        ]);
    }

    /**
     * The reference the catalogue will address this generation by once its
     * output file exists -- returned up front so the model can name it in the
     * same turn it was made.
     */
    public static function refFor(AbstractLibraryItemEntity $item): string
    {
        $output = method_exists($item, 'getOutputFile')
            ? $item->getOutputFile()
            : null;

        return $output
            ? ConversationMediaCatalogue::ref($output)
            : '';
    }

    private static function encode(array $payload): string
    {
        return json_encode(
            array_filter(
                $payload,
                static fn($v) => $v !== null && $v !== ''
            ),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }
}
