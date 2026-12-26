<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateMessageCommandHandler;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\EmbeddingSearch;
use Billing\Domain\Services\BillingService;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

/** The Chat knew neither the name nor the whole text of a joined document, only five nameless passages (25/12). */
final class JoinedFileReadingTest extends TestCase
{
    private MessageEntity $message;

    public function testAJoinedFileIsNamedThenReadPageAfterPage(): void
    {
        $tool = $this->toolOver(['Devis Awa.txt', 'Devis Awa.txt'], str_repeat('é', 30000) . 'Total : 450 000');

        $told = (string) $tool->getSystemInstructions($this->message);
        self::assertStringContainsString('"Devis Awa.txt","Devis Awa.txt (2)"', $told);

        self::assertStringStartsWith('Page 1 of 2.', $this->read($tool, ['file' => 'Devis Awa.txt']));
        $last = $this->read($tool, ['file' => 'Devis Awa.txt', 'page' => 2]);
        self::assertStringContainsString('Total : 450 000', $last);
        self::assertStringNotContainsString('é', $last);
    }

    public function testAWrongNameSaysWhichOnesExistAndAScanSaysSo(): void
    {
        $tool = $this->toolOver(['Scan.pdf'], '');
        foreach (['Autre.pdf' => 'Scan.pdf', 'Scan.pdf' => 'scan or a picture'] as $name => $said) {
            try {
                $this->read($tool, ['file' => $name]);
                self::fail('Nothing to read.');
            } catch (CallException $e) {
                self::assertStringContainsString($said, $e->getMessage());
            }
        }
    }

    /** The index comes from another service: down, it no longer makes the whole message fail (real trial of 25/12). */
    public function testAFileWhoseIndexIsDownIsStillJoined(): void
    {
        $this->toolOver(['Contrat.txt'], 'Préavis');
        [$file] = iterator_to_array($this->message->getFiles(), false);
        $services = $this->createMock(AiServiceFactoryInterface::class);
        $services->method('create')->willThrowException(new \RuntimeException('The key is incorrect.'));
        $reader = $this->createMock(DocumentReader::class);
        $reader->method('read')->willReturn('Préavis');
        $class = new \ReflectionClass(GenerateMessageCommandHandler::class);
        $handler = $class->newInstanceWithoutConstructor();
        $given = ['reader' => $reader, 'factory' => $services, 'embeddingModel' => 'small', 'reservations' => null,
            'logger' => null];
        foreach ($given as $name => $value) {
            $class->getProperty($name)->setValue($handler, $value);
        }
        $workspace = $this->message->getConversation()->getWorkspace();

        $index = $class->getMethod('index')->invoke($handler, $file, 'bytes', 'txt', $workspace, 'embedding:0', 'run');
        self::assertSame([], iterator_to_array($index, false));
        self::assertFalse($file->isVectorized());
    }

    /** @param array<string,mixed> $params */
    private function read(EmbeddingSearch $tool, array $params): string
    {
        $conversation = $this->message->getConversation();

        return $tool->call($conversation, $conversation->getWorkspace(), $conversation->getUser(), null, $params)->content;
    }

    /** @param list<string> $names */
    private function toolOver(array $names, string $text): EmbeddingSearch
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->message = Fixtures::userMessage(Fixtures::conversation($workspace, $user), $user, 'Résume');
        foreach ($names as $name) {
            $file = new FileEntity(
                new Storage('local'),
                new ObjectKey('k/file.txt'),
                new Url('https://files.example/file.txt'),
                new Size(10)
            );
            $file->addMeta('name', $name);
            $this->message->addFile($file);
        }
        $files = $this->createMock(FileService::class);
        $files->method('getFileContents')->willReturn('bytes');
        $reader = $this->createMock(DocumentReader::class);
        $reader->method('read')->willReturn($text);

        return new EmbeddingSearch(
            $this->createMock(AiServiceFactoryInterface::class),
            $this->createMock(VectorStoreInterface::class),
            $this->createMock(BillingService::class),
            files: $files,
            reader: $reader,
        );
    }
}
