<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use OutOfRangeException;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #701: the n-th image of a batch, sent as a reference (`source_image_ids[]`,
 * the Studio's route for the image to edit when the model takes it as a
 * reference), left as the item's first image. Each id may now name its
 * output in `source_image_file_ids[]`.
 */
final class ImagesApiChosenOutputTest extends TestCase
{
    private ImageEntity $source;

    /** @var list<ImageFileEntity> */
    private array $outputs = [];

    private UserEntity $user;

    protected function setUp(): void
    {
        $this->user = new UserEntity(
            new Email('batch@example.test'),
            new FirstName('Batch'),
            new LastName('Tester'),
        );
        $this->source = new ImageEntity($this->user->getCurrentWorkspace(), $this->user, new Model('fal-ai/batch'));
        $this->outputs = [];
        for ($i = 1; $i <= 3; $i++) {
            $file = new ImageFileEntity(
                new Storage('local'),
                new ObjectKey("ws/out-$i.png"),
                new Url("https://cdn.test/ws/out-$i.png"),
                new Size(strlen(self::pixel($i))),
                new Width(1),
                new Height(1),
                new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
            );
            $this->source->addOutputFile($file);
            $this->outputs[] = $file;
        }
    }

    public function testTheChosenOutputLeavesAsTheReference(): void
    {
        $images = $this->sentImages([
            'source_image_ids' => [(string) $this->source->getId()],
            'source_image_targets' => ['images'],
            'source_image_file_ids' => [(string) $this->outputs[1]->getId()],
        ]);

        self::assertSame([self::pixel(2)], $images);
    }

    public function testEachIdTakesItsOwnOutputAndAnEmptyOneIsTheMainImage(): void
    {
        $images = $this->sentImages([
            'source_image_ids' => [(string) $this->source->getId(), (string) $this->source->getId()],
            'source_image_targets' => ['images', 'images'],
            'source_image_file_ids' => ['', (string) $this->outputs[2]->getId()],
        ]);

        self::assertSame([self::pixel(1), self::pixel(3)], $images);
    }

    public function testWithoutFileIdsTheMainImageLeavesAsBefore(): void
    {
        $images = $this->sentImages([
            'source_image_ids' => [(string) $this->source->getId()],
            'source_image_targets' => ['images'],
        ]);

        self::assertSame([self::pixel(1)], $images);
    }

    public function testAFileIdThatIsNotOneOfTheItemsOutputsIsNotFound(): void
    {
        try {
            $this->sentImages([
                'source_image_ids' => [(string) $this->source->getId()],
                'source_image_targets' => ['images'],
                'source_image_file_ids' => [(string) new Id()],
            ]);
            self::fail('A file outside the item must not be read.');
        } catch (NotFoundException $error) {
            self::assertSame('source_image_file_ids', $error->param);
        }
    }

    public function testAnInputFileOfTheItemIsNotOneOfItsOutputs(): void
    {
        $input = new ImageFileEntity(
            new Storage('local'),
            new ObjectKey('ws/out-3.png'),
            new Url('https://cdn.test/ws/out-3.png'),
            new Size(strlen(self::pixel(3))),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        );
        $this->source->addInputFile($input);

        try {
            $this->sentImages([
                'source_image_ids' => [(string) $this->source->getId()],
                'source_image_targets' => ['images'],
                'source_image_file_ids' => [(string) $input->getId()],
            ]);
            self::fail('Only an output of the item may leave.');
        } catch (NotFoundException $error) {
            self::assertSame('source_image_file_ids', $error->param);
        }
    }

    public function testFileIdsThatDoNotPairWithTheIdsAreRefused(): void
    {
        try {
            $this->sentImages([
                'source_image_ids' => [(string) $this->source->getId(), (string) $this->source->getId()],
                'source_image_targets' => ['images', 'images'],
                'source_image_file_ids' => [(string) $this->outputs[1]->getId()],
            ]);
            self::fail('Unpaired file ids must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('source_image_file_ids', $error->param);
        }
    }

    /**
     * The bytes of each image the command carries to the provider.
     *
     * @param array<string,mixed> $payload
     * @return list<string>
     */
    private function sentImages(array $payload): array
    {
        $repo = $this->createStub(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')->willReturn($this->source);

        $files = $this->createStub(FileService::class);
        $files->method('getFileContents')->willReturnCallback(
            static fn(AbstractFileEntity $file): string => self::pixel(
                (int) substr(basename($file->getObjectKey()->value, '.png'), strlen('out-')),
            ),
        );

        $sent = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (object $cmd) use (&$sent): never {
                $sent[] = $cmd;
                throw new OutOfRangeException('stop after dispatch');
            },
        );

        $handler = new ImagesApi(
            $this->createStub(Validator::class),
            $dispatcher,
            $repo,
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $files,
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            new PresetRequestComposer(),
        );

        $request = (new ServerRequest(uri: 'https://app.test/api/ai/images', method: 'POST'))
            ->withAttribute(WorkspaceEntity::class, $this->user->getCurrentWorkspace())
            ->withAttribute(UserEntity::class, $this->user)
            ->withParsedBody(['model' => 'xai/grok-imagine-image', 'prompt' => 'p', ...$payload]);

        try {
            $handler->handle($request);
        } catch (OutOfRangeException) {
        }

        self::assertCount(1, $sent);
        self::assertInstanceOf(GenerateImageCommand::class, $sent[0]);

        return array_map(
            static fn(UploadedFileInterface $image): string => (string) $image->getStream(),
            $sent[0]->params['images'] ?? [],
        );
    }

    /** A one-pixel PNG whose bytes differ with $shade. */
    private static function pixel(int $shade): string
    {
        $image = imagecreatetruecolor(1, 1);
        imagesetpixel($image, 0, 0, (int) imagecolorallocate($image, $shade * 10, 0, 0));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
