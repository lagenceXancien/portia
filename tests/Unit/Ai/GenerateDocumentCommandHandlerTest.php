<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateDocumentCommandHandler;
use Ai\Application\Commands\GenerateDocumentCommand;
use Ai\Application\Services\SelectedSourceContextBuilder;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Title\GenerateTitleResponse;
use Ai\Domain\Title\TitleServiceInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Application\Services\AccessibleDataUnitResolver;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Tests\Support\Fixtures;
use PHPUnit\Framework\TestCase;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderContextBuilder;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

final class GenerateDocumentCommandHandlerTest extends TestCase
{
    public function testWriterGeneratesDocumentWithoutLegacyFolderContext(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $capturedParams = null;

        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion
            ->expects(self::once())
            ->method('generateCompletion')
            ->willReturnCallback(function ($model, array $params) use (&$capturedParams) {
                $capturedParams = $params;

                return $this->completionStream('Generated document');
            });

        $title = $this->createMock(TitleServiceInterface::class);
        $title
            ->expects(self::once())
            ->method('generateTitle')
            ->willReturn(new GenerateTitleResponse(
                new Title('Document title'),
                new CreditCount(1)
            ));

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::exactly(2))
            ->method('create')
            ->willReturnCallback(function (string $name) use ($completion, $title) {
                return match ($name) {
                    CompletionServiceInterface::class => $completion,
                    TitleServiceInterface::class => $title,
                };
            });

        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo
            ->expects(self::once())
            ->method('add')
            ->with(self::isInstanceOf(DocumentEntity::class));

        $cmd = new GenerateDocumentCommand(
            $workspace,
            $user,
            'test-document-model',
            'Write a proposal'
        );

        $doc = $this->drain($this->handler($factory, $repo)->handle($cmd));

        self::assertInstanceOf(DocumentEntity::class, $doc);
        self::assertIsArray($capturedParams);
        self::assertStringNotContainsString('Client Room context:', $capturedParams['prompt']);
        self::assertSame('Write a proposal', $capturedParams['prompt']);
    }

    private function handler(
        AiServiceFactoryInterface $factory,
        LibraryItemRepositoryInterface $repo,
    ): GenerateDocumentCommandHandler {
        return new GenerateDocumentCommandHandler(
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(WorkspaceRepositoryInterface::class),
            $this->createMock(PresetRepositoryInterface::class),
            $repo,
            $this->createMock(WorkFolderRepositoryInterface::class),
            $this->createMock(AccessibleDataUnitResolver::class),
            $this->createMock(ParserService::class),
            $factory,
            $this->createMock(SelectedSourceContextBuilder::class),
            $this->createMock(WorkFolderContextBuilder::class),
            $this->createMock(EventDispatcherInterface::class),
        );
    }

    /**
     * @return \Generator<int,Chunk,null,CreditCount>
     */
    private function completionStream(string $text): \Generator
    {
        yield new Chunk(new Token($text));

        return new CreditCount(2);
    }

    /**
     * @param \Generator<int,Chunk,null,DocumentEntity> $generator
     */
    private function drain(\Generator $generator): DocumentEntity
    {
        foreach ($generator as $_) {
        }

        return $generator->getReturn();
    }
}
