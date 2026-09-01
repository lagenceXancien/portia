<?php

declare(strict_types=1);

namespace Tests\Unit\Preset;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\PlanConfig;
use League\CommonMark\CommonMarkConverter;
use PHPUnit\Framework\TestCase;
use Preset\Application\CommandHandlers\CreatePresetCommandHandler;
use Preset\Application\Commands\CreatePresetCommand;
use Preset\Application\Services\OutputTemplateDataBuilder;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\Placeholder\PlaceholderFactory;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Scope;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;

final class PromptKitTemplateServicesTest extends TestCase
{
    public function testTablePlaceholderRendersMarkdownRows(): void
    {
        $parser = new ParserService(new PlaceholderFactory());
        $template = 'Items: { line_items | type:table | columns:description=Description;quantity=Qty }';

        $rendered = $parser->fillTemplate($template, [
            'line_items' => [
                [
                    'description' => 'Audit | strategy',
                    'quantity' => 2,
                ],
                [
                    'description' => '',
                    'quantity' => '',
                ],
            ],
        ]);

        self::assertStringContainsString('| Description | Qty |', $rendered);
        self::assertStringContainsString('| Audit \| strategy | 2 |', $rendered);
        self::assertStringNotContainsString('line_items', $rendered);
    }

    public function testOutputTemplateDataBuilderSplitsScalarsAndCollections(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $document = new DocumentEntity(
            $workspace,
            $user,
            new Model('test-document-model'),
            new Title('Export title'),
            null,
            RequestParams::fromArray([
                'client_name' => 'Acme',
                'approved' => true,
                'line_items' => [
                    [
                        'description' => 'Discovery',
                        'amount' => 1200,
                    ],
                ],
            ])
        );
        $document->setContent(new Content('# Heading'));

        $builder = new OutputTemplateDataBuilder(new CommonMarkConverter());
        $data = $builder->build($document);

        self::assertSame('Acme', $data['scalars']['client_name']);
        self::assertSame('1', $data['scalars']['approved']);
        self::assertSame('Export title', $data['scalars']['document_title']);
        self::assertStringContainsString('<h1>Heading</h1>', $data['scalars']['document_html']);
        self::assertSame('Discovery', $data['collections']['line_items'][0]['description']);
        self::assertArrayNotHasKey('line_items', $data['scalars']);
    }

    public function testWriterPlanConfigKeepsPromptKitLimits(): void
    {
        $config = new PlanConfig([
            'writer' => [
                'is_enabled' => true,
                'model' => 'gpt-4.1-mini',
                'custom_templates_limit' => '5',
                'workspace_templates_enabled' => true,
            ],
        ]);

        self::assertTrue($config->writer->isEnabled);
        self::assertSame(5, $config->writer->customTemplatesLimit);
        self::assertTrue($config->writer->workspaceTemplatesEnabled);

        $serialized = $config->toArray();
        self::assertSame(5, $serialized['writer']['custom_templates_limit']);
        self::assertTrue($serialized['writer']['workspace_templates_enabled']);
    }

    public function testPersonalPromptKitTemplateMayReuseExistingPromptText(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $repo = $this->createMock(PresetRepositoryInterface::class);
        $repo->method('sort')->willReturnSelf();
        $repo->method('setMaxResults')->willReturnSelf();
        $repo->method('getIterator')->willReturn(new \ArrayIterator());
        $repo->expects(self::never())->method('ofTemplate');
        $repo->expects(self::once())->method('add')->willReturnSelf();

        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::once())->method('dispatch');
        $bus = $this->createMock(Dispatcher::class);

        $command = (new CreatePresetCommand('completion', 'Reusable prompt'))
            ->setTemplate('Write a concise summary.')
            ->setScope(Scope::USER);
        $command->user = $user;
        $command->workspace = $workspace;

        $preset = (new CreatePresetCommandHandler($repo, $events, $bus))
            ->handle($command);

        self::assertSame(Scope::USER, $preset->getScope());
        self::assertSame($user, $preset->getUser());
        self::assertSame($workspace, $preset->getWorkspace());
    }
}
