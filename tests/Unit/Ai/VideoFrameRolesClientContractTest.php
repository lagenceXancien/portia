<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #443, the screen and the server together: the requests of
 * tests/Fixtures/video-frame-roles-requests.json are the ones the mounted Video Studio writes
 * (tests/js/reference-role-menu.test.js asserts it, field for field). Each one goes here through the
 * real VideoApi, then the real VideoService with the real card of Seedance 2.5: none is refused, and
 * each image reaches the provider in the place its card showed -- start, end or reference.
 *
 * An image picked in the Library is in the fixture as `{"library": id, "picture": name}`: the
 * repository hands it over and its file carries the bytes of that picture, so the provider's body
 * tells where the `frame_library_item_positions[]` of the screen placed it. A video to edit picked in
 * the Library (01/12) is `"video": {"library": id, "picture": name}`: the repository hands over a
 * video whose file is at that name, and the provider must get it as the video to edit.
 *
 * Doubles: the dispatcher (it hands over the command), the Library's repository and files, fal's
 * client and the workspace.
 */
final class VideoFrameRolesClientContractTest extends TestCase
{
    private const MODEL = 'bytedance/seedance-2.5';

    /**
     * @dataProvider requestsOfTheScreen
     *
     * @param list<string> $cards
     * @param array<string,string> $library the picture of each Library image, by id
     * @param list<array{0:string,1:string}> $fields
     * @param array<string,string|list<string>> $provider
     * @param array{library:string,picture:string}|null $video the video to edit, picked in the Library
     */
    public function testARequestWrittenByTheScreenIsAcceptedAndPlacesEachImageAsItsCardSaid(
        string $prompt,
        array $cards,
        array $library,
        array $fields,
        string $endpoint,
        array $provider,
        ?array $video = null,
    ): void {
        $command = $this->post($prompt, $fields, $library, $video);

        [$sentTo, $body] = $this->generate($command->params);

        self::assertSame($endpoint, $sentTo);

        foreach (['image_url', 'end_image_url', 'image_urls'] as $field) {
            if (!array_key_exists($field, $provider)) {
                self::assertArrayNotHasKey($field, $body, "The provider must not get « $field ».");

                continue;
            }

            $expected = is_array($provider[$field])
                ? array_map(static fn (string $name): string => self::url($name), $provider[$field])
                : self::url($provider[$field]);
            self::assertSame($expected, $body[$field]);
        }

        // What the cards said is what the provider got: no card says « Start » for an image sent elsewhere.
        // A start or end card shows its @tag, then its role: « @Image1 · Start ».
        $roles = array_map(static fn (string $card): string => explode(' · ', $card)[1] ?? '', $cards);
        self::assertSame(in_array('Start', $roles, true), isset($body['image_url']));
        self::assertSame(in_array('End', $roles, true), isset($body['end_image_url']));

        // The video to edit reaches the provider as such, whatever the images became.
        if ($video !== null) {
            self::assertSame([self::videoUrl($video['picture'])], $body['video_urls'] ?? null);
            self::assertSame('editing', $body['task'] ?? null);
        } else {
            self::assertArrayNotHasKey('task', $body);
        }
    }

    public static function requestsOfTheScreen(): iterable
    {
        $cases = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/video-frame-roles-requests.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        foreach ($cases as $case) {
            $library = [];
            foreach ($case['images'] as $image) {
                if (is_array($image)) {
                    $library[$image['library']] = $image['picture'];
                }
            }

            yield $case['name'] => [
                $case['prompt'],
                $case['cards'],
                $library,
                $case['fields'],
                $case['endpoint'],
                $case['provider'],
                $case['video'] ?? null,
            ];
        }
    }

    public function testTheFixtureCoversChosenAndDeducedRoles(): void
    {
        $withRoles = 0;
        $without = 0;
        $fromLibrary = 0;
        foreach (self::requestsOfTheScreen() as $case) {
            in_array('frame_roles[]', array_column($case[3], 0), true) ? $withRoles++ : $without++;
            $fromLibrary += $case[2] === [] ? 0 : 1;
        }

        self::assertGreaterThanOrEqual(5, $withRoles);
        self::assertGreaterThanOrEqual(3, $without);
        self::assertGreaterThanOrEqual(3, $fromLibrary);
        // A video to edit beside the images (01/12): with nothing chosen, and after a start or an
        // end was chosen, which the video then holds back.
        self::assertGreaterThanOrEqual(3, count(array_filter(
            iterator_to_array(self::requestsOfTheScreen()),
            static fn (array $case): bool => $case[6] !== null
        )));
    }

    /**
     * The form as PHP reads it: `name[]` fields become lists, the files of `frames[]` are uploads.
     *
     * @param list<array{0:string,1:string}> $fields
     * @param array<string,string> $library
     * @param array{library:string,picture:string}|null $video
     */
    private function post(string $prompt, array $fields, array $library = [], ?array $video = null): GenerateVideoCommand
    {
        $query = [];
        $files = [];
        foreach ($fields as [$field, $value]) {
            if ($field === 'frames[]') {
                $bytes = self::png($value);
                $files[] = new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, $value, 'image/png');

                continue;
            }

            $query[] = rawurlencode($field) . '=' . rawurlencode($value);
        }
        $query[] = 'model=' . rawurlencode(self::MODEL);
        $query[] = 'prompt=' . rawurlencode($prompt);
        parse_str(implode('&', $query), $parsed);

        $user = new UserEntity(new Email('roles@example.test'), new FirstName('Image'), new LastName('Roles'));
        $captured = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static function (GenerateVideoCommand $command) use (&$captured): bool {
                $captured = $command;

                return true;
            }))
            ->willReturn(new VideoEntity($user->getCurrentWorkspace(), $user, new Model(self::MODEL)));

        $validator = $this->createMock(Validator::class);
        $validator->method('validateRequest');

        // The Library: each id of the fixture is an image of the workspace, its file the bytes of its picture.
        $pictures = [];
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('ofId')->willReturnCallback(
            static function ($id) use ($library, $video, $user, &$pictures): ImageEntity|VideoEntity {
                if ($video !== null && (string) $id->getValue() === $video['library']) {
                    $source = new VideoEntity($user->getCurrentWorkspace(), $user, new Model(self::MODEL));
                    $source->setOutputFile(new FileEntity(
                        new Storage('local'),
                        new ObjectKey('videos/' . $video['picture']),
                        new Url(self::videoUrl($video['picture'])),
                        new Size(4096),
                    ));

                    return $source;
                }

                $picture = $library[(string) $id->getValue()] ?? self::fail('A Library image the screen did not pick.');
                $file = new ImageFileEntity(
                    new Storage('local'),
                    new ObjectKey('frames/' . $picture),
                    new Url('https://example.test/frames/' . $picture),
                    new Size(1024),
                    new Width(8),
                    new Height(8),
                    new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
                );
                $pictures[spl_object_id($file)] = $picture;
                $image = new ImageEntity($user->getCurrentWorkspace(), $user, new Model('fal-ai/image'));
                $image->setOutputFile($file);

                return $image;
            }
        );
        $fileService = $this->createMock(FileService::class);
        $fileService->method('getFileContents')->willReturnCallback(
            static function ($file) use (&$pictures): string {
                return self::png($pictures[spl_object_id($file)]);
            }
        );

        $api = new VideoApi(
            $validator,
            $dispatcher,
            $repository,
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $fileService,
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(\Presentation\AccessControls\PresetAccessControl::class),
            $this->createStub(\Preset\Application\Services\PresetRequestComposer::class),
        );

        $api->handle(
            (new ServerRequest())
                ->withAttribute(UserEntity::class, $user)
                ->withAttribute(WorkspaceEntity::class, $user->getCurrentWorkspace())
                ->withUploadedFiles($files === [] ? [] : ['frames' => $files])
                ->withParsedBody($parsed)
        );

        self::assertInstanceOf(GenerateVideoCommand::class, $captured);
        self::assertSame(self::MODEL, $captured->model->value);

        return $captured;
    }

    /**
     * @param array<string,mixed> $params what the command carries to the service
     *
     * @return array{0:string,1:array<string,mixed>} the provider's endpoint and the body it received
     */
    private function generate(array $params): array
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasSufficientCredit')->willReturn(true);
        $workspace->method('allocate')->willReturnCallback(static fn (CreditCount $credit) => $workspace);

        $sent = [];
        $client = $this->createMock(FalAiClient::class);
        // An upload is named after the picture it carries, so the body says which image went where.
        $client->method('uploadFileToCdn')->willReturnCallback(static function (string $contents): string {
            foreach (['a.png', 'b.png', 'c.png'] as $name) {
                if ($contents === self::png($name)) {
                    return self::url($name);
                }
            }

            self::fail('An upload that is none of the images of the request.');
        });
        $client->expects(self::once())->method('sendRequest')->willReturnCallback(
            static function (string $method, string $endpoint, array $body) use (&$sent): Response {
                $sent = [$endpoint, $body];
                $response = new Response();
                $response->getBody()->write((string) json_encode(['request_id' => 'r1', 'response_url' => 'https://queue.fal.run/r1']));
                $response->getBody()->rewind();

                return $response;
            }
        );

        $registry = $this->registry();
        $service = new VideoService(
            $client,
            new Helper('example.test', '1'),
            new CostCalculator($registry, [self::MODEL => 23.54]),
            $registry,
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );

        $service->generateVideo($workspace, $this->createMock(UserEntity::class), new Model(self::MODEL), $params);

        return [$sent[0], $sent[1]];
    }

    private static function url(string $name): string
    {
        return 'https://cdn.test/' . $name;
    }

    private static function videoUrl(string $name): string
    {
        return 'https://example.test/videos/' . $name;
    }

    /** A real picture for each name, each of its own width, so one is told from another by its bytes. */
    private static function png(string $name): string
    {
        static $made = [];

        if (!isset($made[$name])) {
            $image = imagecreatetruecolor(8 + ord($name[0]) - ord('a'), 8);
            ob_start();
            imagepng($image);
            $made[$name] = (string) ob_get_clean();
        }

        return $made[$name];
    }

    private function registry(): ModelRegistry
    {
        $directory = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        )['directory'];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'directory' ? $directory : null);

        return $registry;
    }
}
