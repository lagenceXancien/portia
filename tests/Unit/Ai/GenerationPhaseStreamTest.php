<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\GenerationPhase;
use PHPUnit\Framework\TestCase;
use Presentation\EventStream\Streamer;
use ReflectionProperty;
use Ai\Domain\ValueObjects\Stream\FinishPart;
use RuntimeException;

final class GenerationPhaseStreamTest extends TestCase
{
    public function testChunkSerializesGenerationPhase(): void
    {
        $chunk = (new Chunk(new GenerationPhase('model', 'Connexion au modèle...')))
            ->withAttribute('message_id', 'message-1');

        self::assertSame([
            'data' => [
                'phase' => 'model',
                'label' => 'Connexion au modèle...',
            ],
            'attributes' => [
                'message_id' => 'message-1',
            ],
        ], $chunk->jsonSerialize());
    }

    public function testStreamerMapsGenerationPhaseToPhaseEvent(): void
    {
        $streamer = new Streamer();
        $opened = new ReflectionProperty(Streamer::class, 'isOpened');
        $opened->setAccessible(true);
        $opened->setValue($streamer, true);

        ob_start();
        $streamer->stream($this->phaseStream());
        $output = ob_get_clean();

        self::assertIsString($output);
        self::assertStringContainsString('event: phase', $output);
        self::assertStringContainsString('"phase":"model"', $output);
        self::assertStringContainsString('"message_id":"message-1"', $output);
    }

    public function testFinishPartCarriesDurableTerminalMetadata(): void
    {
        $part = new FinishPart(
            'completed',
            'run-1',
            'conversation-1',
            'message-1',
            true
        );

        self::assertSame([
            'type' => 'finish',
            'status' => 'completed',
            'run_id' => 'run-1',
            'conversation_id' => 'conversation-1',
            'message_id' => 'message-1',
            'persisted' => true,
            'attributes' => [],
        ], $part->jsonSerialize());
    }

    public function testStreamerMasksUnexpectedExceptionsAndTerminates(): void
    {
        $streamer = new Streamer();
        $opened = new ReflectionProperty(Streamer::class, 'isOpened');
        $opened->setAccessible(true);
        $opened->setValue($streamer, true);

        ob_start();
        $streamer->stream($this->failingStream());
        $output = (string) ob_get_clean();

        self::assertStringNotContainsString('provider-secret', $output);
        self::assertStringContainsString('"code":"stream_failed"', $output);
        self::assertStringContainsString('event: finish', $output);
        self::assertStringContainsString('"status":"failed"', $output);
        self::assertStringContainsString('"run_id":null', $output);
        self::assertStringContainsString('"conversation_id":null', $output);
        self::assertStringContainsString('"message_id":null', $output);
        self::assertFalse($opened->getValue($streamer));
    }

    public function testStreamerNeverEmitsASecondFinishAfterTerminalPart(): void
    {
        $streamer = new Streamer();
        $opened = new ReflectionProperty(Streamer::class, 'isOpened');
        $opened->setAccessible(true);
        $opened->setValue($streamer, true);

        ob_start();
        $streamer->stream($this->finishThenFailStream());
        $output = (string) ob_get_clean();

        self::assertSame(1, substr_count($output, 'event: finish'));
        self::assertStringNotContainsString('stream_failed', $output);
    }

    public function testStreamerSubstitutesInvalidUtf8AndKeepsValidSseLines(): void
    {
        $streamer = new Streamer();

        ob_start();
        $streamer->sendEvent(
            "message\ninjected",
            ['text' => "first line\ninvalid:\xB1"]
        );
        $output = (string) ob_get_clean();

        self::assertStringContainsString('event: messageinjected', $output);
        self::assertStringNotContainsString("\nevent: injected", $output);

        $dataLines = array_values(array_filter(
            preg_split('/\R/', $output) ?: [],
            static fn(string $line): bool => str_starts_with($line, 'data: ')
        ));
        self::assertNotEmpty($dataLines);
        foreach ($dataLines as $line) {
            $decoded = json_decode(substr($line, 6), true, 512, JSON_THROW_ON_ERROR);
            self::assertStringContainsString('invalid:', $decoded['text']);
        }
    }

    /**
     * @return \Generator<int,Chunk>
     */
    private function phaseStream(): \Generator
    {
        yield (new Chunk(new GenerationPhase('model')))
            ->withAttribute('message_id', 'message-1');
    }

    private function failingStream(): \Generator
    {
        if (false) {
            yield null;
        }

        throw new RuntimeException('provider-secret');
    }

    private function finishThenFailStream(): \Generator
    {
        yield new FinishPart(
            'completed',
            'run-1',
            'conversation-1',
            'message-1',
            true
        );

        throw new RuntimeException('late-cleanup-error');
    }
}
