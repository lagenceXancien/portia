<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ElevenLabs\Client;
use Ai\Infrastructure\Services\ElevenLabs\TranscriptionService;
use Billing\Domain\ValueObjects\CreditCount;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

/** 10/11 : Scribe v2 pour les Réunions et les sous-titres, à la place des modèles OpenAI arrêtés le 26/02/2027. */
final class ElevenLabsTranscriptionTest extends TestCase
{
    private const ANSWER = [
        'transcription_id' => 'tr_1',
        'language_code' => 'fra',
        'audio_duration_secs' => 9.5,
        'text' => 'Bonjour à tous. Oui.',
        'words' => [
            ['text' => 'Bonjour', 'start' => 0.1, 'end' => 0.5, 'type' => 'word', 'speaker_id' => 'speaker_3'],
            ['text' => ' ', 'start' => 0.5, 'end' => 0.6, 'type' => 'spacing', 'speaker_id' => 'speaker_3'],
            ['text' => 'à', 'start' => 0.6, 'end' => 0.7, 'type' => 'word', 'speaker_id' => 'speaker_3'],
            ['text' => ' ', 'start' => 0.7, 'end' => 0.8, 'type' => 'spacing', 'speaker_id' => 'speaker_3'],
            ['text' => 'tous.', 'start' => 0.8, 'end' => 1.2, 'type' => 'word', 'speaker_id' => 'speaker_3'],
            ['text' => '(rires)', 'start' => 1.3, 'end' => 2.0, 'type' => 'audio_event', 'speaker_id' => 'speaker_0'],
            ['text' => ' ', 'start' => 1.2, 'end' => 8.0, 'type' => 'spacing', 'speaker_id' => 'speaker_0'],
            ['text' => 'Oui.', 'start' => 8.0, 'end' => 8.4, 'type' => 'word', 'speaker_id' => 'speaker_0'],
        ],
    ];

    /** @var list<array{0: string, 1: string, 2: array}> */
    private array $calls = [];

    private function service(): TranscriptionService
    {
        $client = $this->createMock(Client::class);
        $client->method('sendRequest')->willReturnCallback(function (string $method, string $path, array $data = []) {
            $this->calls[] = [$method, $path, $data];
            return new Response(200, [], $method === 'POST' ? json_encode(self::ANSWER) : '{}');
        });
        $calc = $this->createMock(CostCalculator::class);
        $calc->method('calculate')->willReturnCallback(fn ($amount) => new CreditCount($amount * 0.0672));

        return new TranscriptionService($client, $calc);
    }

    public function testAMeetingComesBackAsLetteredTurnsAndIsDeletedAtTheProvider(): void
    {
        $answer = $this->service()->generateTranscription(new Model(TranscriptionService::SCRIBE), Utils::streamFor('audio'),
            ['filename' => 'meeting.webm', 'mime_type' => 'audio/webm']);

        $t = $answer->transcription;
        self::assertSame([
            ['text' => 'Bonjour à tous.', 'start' => 0.1, 'end' => 1.2, 'speaker' => 'A'],
            ['text' => 'Oui.', 'start' => 8.0, 'end' => 8.4, 'speaker' => 'B'],
        ], $t->segments);
        self::assertSame([], $t->words, 'a meeting keeps its turns only');
        self::assertSame([9.5, 'fra'], [$t->duration, $t->language]);
        self::assertEqualsWithDelta(9.5 * 0.0672, (float) $answer->cost->value, 1e-9);

        [$post, $delete] = $this->calls;
        self::assertSame(['POST', '/speech-to-text'], [$post[0], $post[1]]);
        self::assertSame(['scribe_v2', 'true', 'word', 'false', '0.15'], [$post[2]['model_id'], $post[2]['diarize'],
            $post[2]['timestamps_granularity'], $post[2]['tag_audio_events'], $post[2]['diarization_threshold']]);
        self::assertSame(['filename' => 'meeting.webm', 'headers' => ['Content-Type' => 'audio/webm']],
            array_diff_key($post[2]['file'], ['resource' => 1]));
        self::assertArrayNotHasKey('num_speakers', $post[2]);
        self::assertSame(['DELETE', '/speech-to-text/transcripts/tr_1'], [$delete[0], $delete[1]]);
    }

    public function testSubtitlesKeepEveryWordAndKnownPeopleReplaceTheThreshold(): void
    {
        $answer = $this->service()->generateTranscription(new Model(TranscriptionService::SCRIBE), Utils::streamFor('audio'),
            ['words' => true, 'num_speakers' => 4, 'language' => 'FR', 'keyterms' => ['Kalao', 'Kalao', '[x]', str_repeat('a', 51), 'un deux trois quatre cinq six']]);

        self::assertSame(['Bonjour', 'à', 'tous.', 'Oui.'], array_column($answer->transcription->words, 'word'));
        $post = $this->calls[0][2];
        self::assertSame(['4', 'fr', ['Kalao', 'x']], [$post['num_speakers'], $post['language_code'], $post['keyterms']]);
        self::assertArrayNotHasKey('diarization_threshold', $post);
    }
}
