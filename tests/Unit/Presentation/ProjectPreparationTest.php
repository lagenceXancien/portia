<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Presentation\Services\ProjectFiling;
use Presentation\Services\ProjectPreparation;
use Presentation\Services\UtilityModelJson;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderLinkRepository;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Lot 9 of « Projets »: « Préparer le projet avec l'IA » costs the price the window says, never for nothing. */
final class ProjectPreparationTest extends TestCase
{
    private array $params = [];

    public function testThePriceSaidIsThePriceDebitedAndBothAreInTheProject(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Promo de Noël', $user);
        $preparation = $this->preparation(json_encode([
            'tasks' => ['Choisir les bougies en promotion', ' ', 'Préparer le visuel', 'Écrire l’annonce', 'Programmer les envois', 'Relancer', 'Faire le bilan', 'De trop'],
            'text' => ['title' => 'Annonce de la promo', 'body' => "Du 1er au 24 décembre, **-20 %** sur toutes nos bougies."],
        ]));

        $price = $preparation->price($workspace);
        // 2 000 words read and 2 500 written at most, at 0,001 credit each: 4,5, said as 5.
        self::assertSame('5', $price->value);

        $prepared = $preparation->prepare($project, $user);

        self::assertSame('995', $workspace->getCreditCount()->value);
        self::assertSame(ProjectPreparation::OUTPUT_TOKENS, $this->params['max_tokens']);
        self::assertSame('5', $prepared['text']->getCost()->value);
        self::assertSame($project, $prepared['text']->getWorkFolder());
        self::assertSame('Annonce de la promo', $prepared['text']->getTitle()->value);
        self::assertSame(
            ['Choisir les bougies en promotion', 'Préparer le visuel', 'Écrire l’annonce', 'Programmer les envois', 'Relancer', 'Faire le bilan'],
            array_map(fn ($task) => $task->getTitle(), $prepared['tasks'])
        );
        self::assertSame($project, $prepared['tasks'][0]->getFolder());
    }

    public function testAnAnswerWithoutATextCostsNothingAndAddsNothing(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Promo de Noël', $user);
        $documents = new InMemoryLibraryItemRepository();
        $preparation = $this->preparation('{"tasks": ["Choisir les bougies"]}', $documents);

        try {
            $preparation->prepare($project, $user);
            self::fail('An answer without a text was used.');
        } catch (InvalidArgumentException) {
        }

        self::assertSame('1000', $workspace->getCreditCount()->value);
        self::assertSame([], iterator_to_array($documents));
    }

    private function preparation(string $answer, ?InMemoryLibraryItemRepository $documents = null): ProjectPreparation
    {
        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion->method('generateCompletion')->willReturnCallback(function (Model $model, array $params) use ($answer): Generator {
            $this->params = $params;

            return (function () use ($answer): Generator {
                yield new TextDeltaPart($answer);

                // What the answer really cost: not what is debited.
                return new CreditCount(0.37);
            })();
        });
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);
        $em = $this->createMock(EntityManagerInterface::class);
        $model = new UtilityModelJson(
            $factory,
            $this->createMock(EventDispatcherInterface::class),
            $em,
            utilityModel: 'utility-test',
            costs: new CostCalculator($this->createMock(ModelRegistry::class), ['utility-test' => 0.001]),
        );

        return new ProjectPreparation(
            $model,
            $documents ?? new InMemoryLibraryItemRepository(),
            new InMemoryWorkFolderTaskRepository(),
            new EditorDocumentFormatter(),
            new ProjectFiling(new InMemoryWorkFolderRepository(), new InMemoryWorkFolderLinkRepository(), $em),
        );
    }
}
