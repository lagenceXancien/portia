<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Settings;
use Preset\Domain\ValueObjects\Template;
use Preset\Domain\ValueObjects\Title;
use Preset\Domain\ValueObjects\Type;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #723: a stray `source_video_target` without any `source_video_id` is ignored without a preset
 * (VideoApiSourceVideoTest::testARequestWithoutASourceVideoIsNotConcerned), and so it is with one:
 * the check made once a locked preset has named its model only concerns a source video.
 */
final class VideoApiPresetStrayTargetTest extends TestCase
{
    public function testAStrayTargetWithoutASourceVideoIsNotRefusedUnderAPresetEither(): void
    {
        $user = new UserEntity(new Email('probe@example.test'), new FirstName('P'), new LastName('Q'));
        $workspace = $user->getCurrentWorkspace();
        $preset = (new PresetEntity(Type::VIDEO_GENERATION, new Title('Locked')))
            ->setModel(new Model('kling/v4'))
            ->setTemplate(new Template('a shot'))
            ->setSettings(new Settings([]))
            ->setLocked(true);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')
            ->willReturnCallback(static fn (GenerateVideoCommand $c): VideoEntity => new VideoEntity($workspace, $user, $c->model));
        $presets = $this->createStub(PresetAccessControl::class);
        $presets->method('denyUnlessPlanGrants')->willReturn($preset);

        $directory = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'), true)['directory'];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->willReturn(true);
        $registry->method('offsetGet')->willReturnCallback(static fn ($k) => $k === 'directory' ? $directory : null);

        $handler = new VideoApi(
            $this->createStub(Validator::class),
            $dispatcher,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $presets,
            new PresetRequestComposer(),
            null,
            null,
            $registry,
        );

        $handler->handle((new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody(['preset' => 'preset-id', 'source_video_target' => 'media:nope']));
    }
}
