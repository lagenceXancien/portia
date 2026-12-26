<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionTools;
use AgentWork\Application\PortiaAccess;
use AgentWork\Application\PortiaAnswer;
use AgentWork\Domain\MissionException;
use PHPUnit\Framework\TestCase;

/** « Models allowed to read internal documents » holds for the Agents too, whatever way they take (22/12). */
final class AgentDocumentModelsTest extends TestCase
{
    private const KEY = 'INTERNAL_KNOWLEDGE_MODELS';
    private ?string $env = null;
    private string|false $process = false;

    protected function setUp(): void
    {
        $this->env = $_ENV[self::KEY] ?? null;
        $this->process = getenv(self::KEY);
        $_ENV[self::KEY] = 'claude-opus-5-6,claude-sonnet-5-5';
        putenv(self::KEY . '=' . $_ENV[self::KEY]);
    }

    protected function tearDown(): void
    {
        unset($_ENV[self::KEY]);
        if ($this->env !== null) {
            $_ENV[self::KEY] = $this->env;
        }
        putenv($this->process === false ? self::KEY : self::KEY . '=' . $this->process);
    }

    public function testAnAllowedModelKeepsWhatTheSheetGives(): void
    {
        $open = new PortiaAccess(configuration: ['model' => 'claude-opus-5-6']);
        self::assertTrue($open->allows(MissionTools::FOLDER_DOCUMENTS, []));
        self::assertTrue($open->allows('project_context', ['handler' => 'folder_context']));
        $closed = new PortiaAccess(configuration: ['model' => 'claude-opus-5-6', 'portia_access' => ['documents' => 'none']]);
        self::assertFalse($closed->allows(MissionTools::FOLDER_DOCUMENTS, []));
    }

    public function testAModelOutsideTheListReadsNoDocumentButKeepsTheRest(): void
    {
        $access = new PortiaAccess(configuration: [
            'model' => 'gpt-5.6-luna',
            'portia_access' => ['documents' => 'write', 'pages' => 'read'],
        ]);
        foreach ([
            [MissionTools::FOLDER_DOCUMENTS, []],
            [MissionTools::FILE_LINK, []],
            ['search', ['handler' => 'knowledge']],
            ['context', ['handler' => 'folder_context']],
        ] as [$name, $tool]) {
            self::assertFalse($access->allows($name, $tool), $name);
        }
        self::assertTrue($access->closes('documents'));
        // What the person joined to the request, the tracking of the folder, the deliverables, the pages.
        self::assertTrue($access->allows('read_selected_document', ['handler' => 'source']));
        self::assertTrue($access->allows(MissionTools::TRACKING, []));
        self::assertTrue($access->allows(MissionTools::DELIVERABLE, []));
        self::assertSame('read', $access->toArray()['pages']);
    }

    public function testASpecialistOutsideTheListClosesTheDocumentsOfTheWholeWork(): void
    {
        $team = static fn (string $model, string $type = 'specialist', string $own = 'claude-opus-5-6'): array => [
            'model' => $own,
            'profile' => ['anthropic' => ['agents' => [['type' => 'self'], ['type' => $type, 'model' => $model]]]],
        ];
        self::assertFalse((new PortiaAccess(configuration: $team('claude-sonnet-5-5')))->closes('documents'));
        self::assertTrue((new PortiaAccess(configuration: $team('claude-haiku-5-5')))->closes('documents'));
        // An advisor counts when the Agent really asks it: one weaker than the Agent is never called.
        $advised = $team('claude-opus-4-1', 'advisor', 'claude-sonnet-5-5');
        self::assertTrue((new PortiaAccess(configuration: $advised))->closes('documents'));
        self::assertFalse((new PortiaAccess(configuration: $team('claude-haiku-5-5', 'advisor')))->closes('documents'));
    }

    public function testTheToolIsRefusedEvenWhenCalledAnyway(): void
    {
        $tools = (new \ReflectionClass(MissionTools::class))->newInstanceWithoutConstructor();
        $mission = static fn (string $model): array => ['payload' => [
            'configuration' => ['model' => $model],
            'sources' => [['type' => 'work_folder']],
        ]];
        self::assertNotSame([], $tools->definition($mission('claude-opus-5-6'), MissionTools::FOLDER_DOCUMENTS));

        $this->expectException(MissionException::class);
        $this->expectExceptionMessage('tool_not_allowed');
        $tools->definition($mission('gpt-5.6-luna'), MissionTools::FOLDER_DOCUMENTS);
    }

    public function testAnAnswerThatHoldsADocumentShowsItsTitleOnly(): void
    {
        $read = static fn (PortiaAccess $access, string $json): string => PortiaAnswer::read($json, $access, 'UTC', false);
        $open = new PortiaAccess();
        $closed = new PortiaAccess(['documents' => 'none']);
        $json = '{"data":[{"object":"document","id":"d1","title":"Budget","content":"SECRET","file":{"url":"/f"}},'
            . '{"object":"preset","title":"Note","params":{}}]}';
        self::assertStringContainsString('SECRET', $read($open, $json));
        self::assertSame('{"data":[{"object":"document","id":"d1","title":"Budget","closed":true},'
            . '{"object":"preset","title":"Note","params":{}}]}', $read($closed, $json));
        self::assertSame('not json', $read($open, 'not json'));
    }

    public function testAPageIsReadWithoutTheTextsOfTheProjectsDocuments(): void
    {
        $read = (new \ReflectionMethod(MissionTools::class, 'pageOnly'))->invoke(null, [
            'title' => 'Weekly',
            'blocks' => [['markdown' => 'Hello']],
            'work_folder_task' => ['title' => 'Write', 'attached_objects' => ['count' => 1, 'items' => [
                ['title' => 'Budget', 'content_excerpt' => 'SECRET'],
            ]]],
            'work_folder_context' => ['links' => [['content_excerpt' => 'SECRET']]],
        ]);
        self::assertSame([
            'title' => 'Weekly',
            'blocks' => [['markdown' => 'Hello']],
            'work_folder_task' => ['title' => 'Write', 'attached_objects' => ['count' => 1, 'items' => [
                ['title' => 'Budget'],
            ]]],
        ], $read);
        self::assertSame(['title' => 'Alone'], (new \ReflectionMethod(MissionTools::class, 'pageOnly'))
            ->invoke(null, ['title' => 'Alone']));
    }
}
