<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\OpenAi\TranscriptionService;
use PHPUnit\Framework\TestCase;

/** 27/10 : la demande au fournisseur, inchangée depuis que les morceaux partent ensemble. */
final class OpenAiTranscriptionBodyTest extends TestCase
{
    public function testMeetingAndSubtitleRequestsKeepTheirFields(): void
    {
        $service = (new \ReflectionClass(TranscriptionService::class))->newInstanceWithoutConstructor();
        $body = new \ReflectionMethod(TranscriptionService::class, 'body');

        $meeting = $body->invoke($service, new Model(TranscriptionService::DIARIZE), 'audio',
            ['filename' => 'p.webm', 'mime_type' => 'audio/webm', 'known_speakers' => ['speaker_A' => 'data:a']]);
        self::assertSame(['resource' => 'audio', 'filename' => 'p.webm', 'headers' => ['Content-Type' => 'audio/webm']], $meeting['file']);
        self::assertSame(['diarized_json', 'auto', ['speaker_A'], ['data:a']], [$meeting['response_format'],
            $meeting['chunking_strategy'], $meeting['known_speaker_names[]'], $meeting['known_speaker_references[]']]);

        $subtitles = $body->invoke($service, new Model('whisper-1'), 'audio', ['words' => true, 'prompt' => ' Portia ']);
        self::assertSame('recording.wav', $subtitles['file']['filename']);
        self::assertSame(['verbose_json', ['word', 'segment'], 'Portia'], [$subtitles['response_format'],
            $subtitles['timestamp_granularities[]'], $subtitles['prompt']]);
        self::assertArrayNotHasKey('known_speaker_names[]', $subtitles);
    }

    /** 10/11 : gpt-transcribe refuse verbose_json et diarized_json ; il prend des langues et des mots-clés. */
    public function testDictationWithGptTranscribeAsksForTextOnly(): void
    {
        $service = (new \ReflectionClass(TranscriptionService::class))->newInstanceWithoutConstructor();
        $body = new \ReflectionMethod(TranscriptionService::class, 'body');

        $dictation = $body->invoke($service, new Model(TranscriptionService::TEXT), 'audio',
            ['language' => 'FR', 'keyterms' => [' Portia ', '', 'Kalao'], 'words' => true, 'prompt' => 'x']);
        self::assertSame(['json', ['fr'], ['Portia', 'Kalao']], [$dictation['response_format'],
            $dictation['languages[]'], $dictation['keywords[]']]);
        self::assertArrayNotHasKey('timestamp_granularities[]', $dictation);
        self::assertArrayNotHasKey('prompt', $dictation);
        self::assertArrayNotHasKey('languages[]', $body->invoke($service, new Model(TranscriptionService::TEXT), 'audio', ['language' => 'french']));
    }
}
