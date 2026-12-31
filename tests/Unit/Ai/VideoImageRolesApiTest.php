<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\InvalidFrameRolesException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #443: the `frame_roles` field of POST /videos, one role per image in the order the images are sent.
 * The real VideoApi; only the dispatcher is a double, and it shows what the command received.
 */
final class VideoImageRolesApiTest extends TestCase
{
    public function testTheRolesReachTheCommandAsANormalizedListOneForEachFrame(): void
    {
        $command = $this->post(['model' => 'bytedance/seedance-2.5', 'frame_roles' => [' Start ', 'END']], uploads: 2);

        self::assertSame(['start', 'end'], $command->params['frame_roles']);
        self::assertCount(2, $command->params['frames']);
    }

    public function testASingleRoleSentAsAScalarIsAListOfOne(): void
    {
        $command = $this->post(['model' => 'bytedance/seedance-2.5', 'frame_roles' => 'reference'], uploads: 1);

        self::assertSame(['reference'], $command->params['frame_roles']);
    }

    public function testTheBracketedFormFieldIsUnderstoodAndNotLeftBehind(): void
    {
        $command = $this->post(['model' => 'bytedance/seedance-2.5', 'frame_roles[]' => ['start']], uploads: 1);

        self::assertSame(['start'], $command->params['frame_roles']);
        self::assertArrayNotHasKey('frame_roles[]', $command->params);
    }

    public function testWithoutRolesNothingIsAddedToTheCommand(): void
    {
        foreach ([[], ['frame_roles' => []], ['frame_roles' => '']] as $extra) {
            $command = $this->post(['model' => 'bytedance/seedance-2.5'] + $extra, uploads: 2);

            self::assertArrayNotHasKey('frame_roles', $command->params);
            self::assertCount(2, $command->params['frames']);
        }
    }

    /**
     * @dataProvider refusedRoles
     */
    public function testWhatIsNotARoleOrNotOnePerImageIsRefusedOnTheRolesField(mixed $roles, int $uploads): void
    {
        try {
            $this->post(['model' => 'bytedance/seedance-2.5', 'frame_roles' => $roles], uploads: $uploads, dispatchExpected: false);
            self::fail('The roles must be refused before the command is dispatched.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('frame_roles', $error->param);
        }
    }

    public static function refusedRoles(): iterable
    {
        yield 'an unknown role' => [['middle'], 1];
        yield 'a role that is not a string' => [[1], 1];
        yield 'fewer roles than images' => [['start'], 2];
        yield 'more roles than images' => [['start', 'end'], 1];
        yield 'roles without images' => [['start'], 0];
    }

    public function testARefusalOfTheServiceIsAnUnprocessableEntityOnTheRolesField(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(new InvalidFrameRolesException(InvalidFrameRolesException::END_WITHOUT_START, 'internal wording'));

        try {
            $this->handler($dispatcher)->handle($this->request(['model' => 'bytedance/seedance-2.5', 'frame_roles' => ['end']], 1));
            self::fail('The refusal must reach the client.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('frame_roles', $error->param);
            self::assertStringContainsString('needs a start image', $error->getMessage());
        }
    }

    private function post(array $payload, int $uploads, bool $dispatchExpected = true): GenerateVideoCommand
    {
        $captured = null;
        $user = $this->user();
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects($dispatchExpected ? self::once() : self::never())
            ->method('dispatch')
            ->with(self::callback(static function (GenerateVideoCommand $command) use (&$captured): bool {
                $captured = $command;

                return true;
            }))
            ->willReturn(new VideoEntity($user->getCurrentWorkspace(), $user, new Model('bytedance/seedance-2.5')));

        $this->handler($dispatcher)->handle($this->request($payload, $uploads, $user));

        return $captured ?? new GenerateVideoCommand($user->getCurrentWorkspace(), $user, 'none');
    }

    private function handler(Dispatcher $dispatcher): VideoApi
    {
        $validator = $this->createMock(Validator::class);
        $validator->method('validateRequest');

        return new VideoApi(
            $validator,
            $dispatcher,
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->createMock(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(\Presentation\AccessControls\PresetAccessControl::class),
            $this->createStub(\Preset\Application\Services\PresetRequestComposer::class),
        );
    }

    private function request(array $payload, int $uploads, ?UserEntity $user = null): ServerRequest
    {
        $user ??= $this->user();
        $files = [];
        for ($i = 0; $i < $uploads; $i++) {
            $files[] = new UploadedFile((new StreamFactory())->createStream('frame'), 5, UPLOAD_ERR_OK, "frame-$i.png", 'image/png');
        }

        return (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(WorkspaceEntity::class, $user->getCurrentWorkspace())
            ->withUploadedFiles($files === [] ? [] : ['frames' => $files])
            ->withParsedBody($payload);
    }

    private function user(): UserEntity
    {
        return new UserEntity(new Email('roles@example.test'), new FirstName('Image'), new LastName('Roles'));
    }
}
