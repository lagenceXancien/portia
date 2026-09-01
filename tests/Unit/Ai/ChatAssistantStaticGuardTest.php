<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Tools\CapabilityRegistry;
use Ai\Infrastructure\Services\Tools\KeyFacts;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ChatAssistantStaticGuardTest extends TestCase
{
    public function testRemovedRuntimeLayerDoesNotReturnInRuntimeCode(): void
    {
        $forbidden = [
            'Assistant' . 'Skill',
            'assistant' . '_skill',
            'Assistant' . 'Runtime',
            'assistant' . '_runtime',
            'assistant' . '_skill_ids',
            'allowed' . 'ToolKeys',
            'skills' . '/compose',
        ];
        $violations = [];

        foreach ($this->sourceFiles() as $file) {
            $content = (string) file_get_contents($file->getPathname());

            foreach ($forbidden as $needle) {
                if (str_contains($content, $needle)) {
                    $violations[] = $this->relativePath($file) . ' contains ' . $needle;
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testAllowedToolsIsEnforcedByRuntimeToolCollection(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3)
            . '/src/Ai/Infrastructure/Services/Tools/ToolCollection.php'
        );

        self::assertStringContainsString('getAllowedTools()', $source);
        self::assertStringContainsString('allowedTools', $source);
        self::assertStringContainsString('KnowledgeBase::LOOKUP_KEY', $source);
    }

    public function testAssistantSourceCreationUsesTheModernBilledPipeline(): void
    {
        $root = dirname(__DIR__, 3);
        $api = (string) file_get_contents(
            $root
            . '/src/Presentation/RequestHandlers/Api/Assistants/CreateDataUnitApi.php'
        );
        $handler = (string) file_get_contents(
            $root
            . '/src/Dataset/Application/CommandHandlers/CreateDataUnitCommandHandler.php'
        );
        $legacyHandler = (string) file_get_contents(
            $root
            . '/src/Assistant/Application/CommandHandlers/CreateDataUnitCommandHandler.php'
        );

        self::assertStringContainsString(
            'use Dataset\\Application\\Commands\\CreateDataUnitCommand;',
            $api
        );
        self::assertStringContainsString('new AttachDataUnitCommand', $api);
        self::assertStringNotContainsString(
            'use Assistant\\Application\\Commands\\CreateDataUnitCommand;',
            $api
        );
        self::assertStringContainsString('CreditReservationService', $handler);
        self::assertStringContainsString('assertCanConsume', $handler);
        self::assertStringContainsString('generateEmbedding', $handler);
        self::assertStringContainsString('ModernCreateDataUnitCommandHandler', $legacyHandler);
        self::assertStringNotContainsString('DataUnitService', $legacyHandler);
        self::assertLessThan(
            strpos($handler, 'generateEmbedding'),
            strpos($handler, 'assertCanConsume')
        );
    }

    public function testEveryChatProviderPassesTheMessageAuthorToTools(): void
    {
        $root = dirname(__DIR__, 3)
            . '/src/Ai/Infrastructure/Services/';
        $providers = ['OpenAi', 'Anthropic', 'Cohere', 'Ollama', 'Custom', 'xAi'];

        foreach ($providers as $provider) {
            $source = (string) file_get_contents(
                $root . $provider . '/MessageService.php'
            );
            self::assertStringContainsString(
                '$message->getUser() ?? $message->getConversation()->getUser()',
                $source,
                $provider . ' must execute tools as the message author.'
            );
            self::assertStringContainsString(
                'new ToolResultPart',
                $source,
                $provider . ' must return explicit tool results.'
            );
        }
    }

    public function testEveryChatToolHasVisibleLabelsAndAnIcon(): void
    {
        $root = dirname(__DIR__, 3);
        $chatTemplate = (string) file_get_contents(
            $root . '/resources/views/templates/app/chat.twig'
        );
        $chatScript = (string) file_get_contents(
            $root . '/resources/assets/js/app/chat.js'
        );
        $editorScript = (string) file_get_contents(
            $root . '/resources/assets/js/app/editor.js'
        );

        $keys = [KeyFacts::LOOKUP_KEY => KeyFacts::LOOKUP_KEY];
        foreach ((new CapabilityRegistry())->all() as $capability) {
            foreach ($capability['tool_keys'] as $key) {
                $keys[$key] = $key;
            }
        }

        foreach ($keys as $key) {
            self::assertGreaterThanOrEqual(
                2,
                substr_count($chatTemplate, "'{$key}':"),
                $key . ' must have completed and processing labels in chat.'
            );
            self::assertStringContainsString(
                "'{$key}':",
                $chatScript,
                $key . ' must have a chat icon.'
            );
            self::assertGreaterThanOrEqual(
                2,
                substr_count($editorScript, $key . ':'),
                $key . ' must have completed and processing labels in editor chat.'
            );
        }
    }

    /**
     * @return iterable<SplFileInfo>
     */
    private function sourceFiles(): iterable
    {
        $root = dirname(__DIR__, 3);
        $directories = ['src', 'resources', 'tests'];
        $extensions = ['php' => true, 'js' => true, 'twig' => true];

        foreach ($directories as $directory) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . DIRECTORY_SEPARATOR . $directory)
            );

            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || !$file->isFile()) {
                    continue;
                }

                if ($file->getPathname() === __FILE__) {
                    continue;
                }

                if (!isset($extensions[$file->getExtension()])) {
                    continue;
                }

                yield $file;
            }
        }
    }

    private function relativePath(SplFileInfo $file): string
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;

        return str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
    }
}
