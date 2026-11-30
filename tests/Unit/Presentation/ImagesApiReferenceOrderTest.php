<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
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
use PHPUnit\Framework\MockObject\MockObject;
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
 * Image Studio, issue #447: a request that mixes library picks and uploaded
 * files can say in which order the model must see them (`reference_order[]`).
 * The real ImagesApi, the command it hands to the dispatcher is what is read.
 */
final class ImagesApiReferenceOrderTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA'
        . '60e6kgAAAABJRU5ErkJggg==';

    private WorkspaceEntity $workspace;
    private UserEntity $user;

    /** @var array<string, ImageEntity> */
    private array $library = [];

    /** @var array<string, string> object key => label written in the file */
    private array $contents = [];

    private FileService&MockObject $files;

    protected function setUp(): void
    {
        $this->user = $this->user('order-owner@example.test');
        $this->workspace = $this->user->getCurrentWorkspace();
        $this->files = $this->createMock(FileService::class);
        $this->files->method('getFileContents')->willReturnCallback(
            fn(ImageFileEntity $file): string => base64_decode(self::PNG)
                . $this->contents[$file->getObjectKey()->value]
        );
    }

    public function testWithoutAnOrderLibraryPicksComeFirstThenFiles(): void
    {
        $a = $this->libraryImage('A');
        $b = $this->libraryImage('B');

        $cmd = $this->generate([
            'source_image_ids' => [$a, $b],
            'source_image_targets' => ['images', 'images'],
        ], ['images' => [$this->upload('f0'), $this->upload('f1')]]);

        self::assertSame(['A', 'B', 'f0', 'f1'], $this->labels($cmd->params['images']));
    }

    public function testAnOrderInterleavesLibraryPicksAndFiles(): void
    {
        $a = $this->libraryImage('A');
        $b = $this->libraryImage('B');

        $cmd = $this->generate([
            'source_image_ids' => [$a, $b],
            'source_image_targets' => ['images', 'images'],
            'reference_order' => ['images:file:1', 'images:library:0', 'images:file:0', 'images:library:1'],
        ], ['images' => [$this->upload('f0'), $this->upload('f1')]]);

        self::assertSame(['f1', 'A', 'f0', 'B'], $this->labels($cmd->params['images']));
    }

    public function testTheOrderMayAlsoComeUnderTheBracketedKeyOrAsASingleValue(): void
    {
        $a = $this->libraryImage('A');
        $ids = ['source_image_ids' => [$a], 'source_image_targets' => ['images']];

        $bracketed = $this->generate(
            $ids + ['reference_order[]' => ['images:file:0', 'images:library:0']],
            ['images' => [$this->upload('f0')]],
        );
        self::assertSame(['f0', 'A'], $this->labels($bracketed->params['images']));

        $single = $this->generate(['reference_order' => 'images:file:0'], ['images' => [$this->upload('f1')]]);
        self::assertSame(['f1'], $this->labels($single->params['images']));
    }

    public function testEachZoneIsOrderedOnItsOwn(): void
    {
        $a = $this->libraryImage('A');
        $m = $this->libraryImage('M');

        $cmd = $this->generate([
            'source_image_ids' => [$a, $m],
            'source_image_targets' => ['images', 'media:model_image'],
            'reference_order' => [
                'media:model_image:file:0', 'media:model_image:library:0',
                'images:file:0', 'images:library:0',
            ],
        ], [
            'images' => [$this->upload('f0')],
            'media_model_image' => [$this->upload('g0')],
        ]);

        self::assertSame(['f0', 'A'], $this->labels($cmd->params['images']));
        self::assertSame(['g0', 'M'], $this->labels($cmd->params['media_model_image']));
    }

    public function testAZoneTheOrderDoesNotNameKeepsTheDefault(): void
    {
        $a = $this->libraryImage('A');
        $m = $this->libraryImage('M');

        $cmd = $this->generate([
            'source_image_ids' => [$a, $m],
            'source_image_targets' => ['images', 'media:model_image'],
            'reference_order' => ['images:file:0', 'images:library:0'],
        ], [
            'images' => [$this->upload('f0')],
            'media_model_image' => [$this->upload('g0')],
        ]);

        self::assertSame(['f0', 'A'], $this->labels($cmd->params['images']));
        self::assertSame(['M', 'g0'], $this->labels($cmd->params['media_model_image']));
    }

    public function testTheOrderIsNotForwardedToTheProviderAsAParam(): void
    {
        $cmd = $this->generate([
            'reference_order' => ['images:file:0'],
        ], ['images' => [$this->upload('f0')]]);

        self::assertSame(['f0'], $this->labels($cmd->params['images']));
        self::assertArrayNotHasKey('reference_order', $cmd->params);
        self::assertArrayNotHasKey('reference_order[]', $cmd->params);
    }

    public function testTwoZonesWithDifferentOrdersEachKeepTheirOwn(): void
    {
        $a = $this->libraryImage('A');
        $b = $this->libraryImage('B');
        $m = $this->libraryImage('M');

        $cmd = $this->generate([
            'source_image_ids' => [$a, $m, $b],
            'source_image_targets' => ['images', 'media:model_image', 'images'],
            'reference_order' => [
                'media:model_image:file:0', 'media:model_image:library:0',
                'images:library:1', 'images:file:0', 'images:library:0',
            ],
        ], [
            'images' => [$this->upload('f0')],
            'media_model_image' => [$this->upload('g0')],
        ]);

        self::assertSame(['B', 'f0', 'A'], $this->labels($cmd->params['images']));
        self::assertSame(['g0', 'M'], $this->labels($cmd->params['media_model_image']));
    }

    /** @dataProvider withOrAndWithoutOrder */
    public function testLibraryPicksWithNoUploadReachTheirZones(bool $withOrder): void
    {
        $a = $this->libraryImage('A');
        $b = $this->libraryImage('B');
        $m = $this->libraryImage('M');

        $payload = [
            'source_image_ids' => [$a, $m, $b],
            'source_image_targets' => ['images', 'media:model_image', 'images'],
        ];
        if ($withOrder) {
            $payload['reference_order'] = ['images:library:1', 'images:library:0', 'media:model_image:library:0'];
        }

        $cmd = $this->generate($payload);

        self::assertSame($withOrder ? ['B', 'A'] : ['A', 'B'], $this->labels($cmd->params['images']));
        self::assertSame(['M'], $this->labels($cmd->params['media_model_image']));
    }

    public function testAnOrderAlsoArrangesFilesWhenNoLibraryPickIsSent(): void
    {
        $cmd = $this->generate([
            'reference_order' => ['images:file:2', 'images:file:0', 'images:file:1'],
        ], ['images' => [$this->upload('f0'), $this->upload('f1'), $this->upload('f2')]]);

        self::assertSame(['f2', 'f0', 'f1'], $this->labels($cmd->params['images']));
    }

    public function testTheBracketedOrderIsNotForwardedToTheProviderEither(): void
    {
        $a = $this->libraryImage('A');

        $cmd = $this->generate([
            'source_image_ids' => [$a],
            'source_image_targets' => ['images'],
            'reference_order[]' => ['images:file:0', 'images:library:0'],
        ], ['images' => [$this->upload('f0')]]);

        self::assertSame(['f0', 'A'], $this->labels($cmd->params['images']));
        self::assertArrayNotHasKey('reference_order[]', $cmd->params);
        self::assertArrayNotHasKey('reference_order', $cmd->params);
    }

    /** @return iterable<string, array{mixed}> */
    public static function emptyOrders(): iterable
    {
        yield 'empty string' => [''];
        yield 'empty list' => [[]];
    }

    /** @dataProvider emptyOrders */
    public function testAnEmptyOrderKeepsTheDefault(mixed $empty): void
    {
        $a = $this->libraryImage('A');

        $cmd = $this->generate([
            'source_image_ids' => [$a],
            'source_image_targets' => ['images'],
            'reference_order' => $empty,
        ], ['images' => [$this->upload('f0')]]);

        self::assertSame(['A', 'f0'], $this->labels($cmd->params['images']));
    }

    public function testASingleValueOrderIsCheckedLikeAList(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        try {
            $this->handler($dispatcher)->handle($this->request([
                'model' => 'target-image',
                'reference_order' => 'images:file:1',
            ], ['images' => [$this->upload('f0')]]));
            self::fail('A single value naming a file that was not sent must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('reference_order', $error->param);
            self::assertStringContainsString('was not sent', $error->getMessage());
        }
    }

    public function testTheApiDocumentsTheTokenTheServerAccepts(): void
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/../../../docs/openapi.json'), true);
        $field = $doc['paths']['/ai/images']['post']['requestBody']['content']['multipart/form-data']['schema']
            ['properties']['reference_order[]'] ?? null;
        self::assertIsArray($field, 'POST /ai/images documents reference_order[]');

        $token = (new \ReflectionClassConstant(\Presentation\Services\ReferenceOrder::class, 'TOKEN'))->getValue();
        self::assertSame('/' . $field['items']['pattern'] . '/D', $token);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function invalidOrders(): iterable
    {
        yield 'duplicate token' => [['images:library:0', 'images:file:0', 'images:file:0'], 'listed twice'];
        yield 'a reference left out' => [['images:library:0', 'images:file:0'], 'every reference'];
        yield 'a token too many' => [
            ['images:library:0', 'images:file:0', 'images:file:1', 'images:file:2'],
            'every reference',
        ];
        yield 'library index out of range' => [['images:library:1', 'images:file:0', 'images:file:1'], 'was not sent'];
        yield 'file index out of range' => [['images:library:0', 'images:file:0', 'images:file:2'], 'was not sent'];
        yield 'a zone that was not sent' => [
            ['images:library:0', 'images:file:0', 'images:file:1', 'media:other:file:0'],
            'every reference',
        ];
        yield 'unknown kind' => [['images:library:0', 'images:file:0', 'images:url:1'], 'must look like'];
        yield 'unknown zone' => [['images:library:0', 'images:file:0', 'frames:file:1'], 'must look like'];
        yield 'negative index' => [['images:library:0', 'images:file:0', 'images:file:-1'], 'must look like'];
        yield 'leading zero' => [['images:library:0', 'images:file:00', 'images:file:1'], 'must look like'];
        yield 'bare index' => [['0', '1', '2'], 'must look like'];
        // Each of these would name a real reference if the token were read loosely.
        yield 'text before the zone' => [['images:library:0', 'images:file:0', 'ximages:file:1'], 'must look like'];
        yield 'trailing newline' => [['images:library:0', 'images:file:0', "images:file:1\n"], 'must look like'];
        yield 'upper-case kind' => [['images:library:0', 'images:file:0', 'images:FILE:1'], 'must look like'];
        yield 'upper-case zone' => [['images:library:0', 'images:file:0', 'IMAGES:file:1'], 'must look like'];
        yield 'seven-digit index' => [['images:library:0', 'images:file:0', 'images:file:1000000'], 'must look like'];
        yield 'empty media key' => [['images:library:0', 'images:file:0', 'media::file:0'], 'must look like'];
        yield 'dotted media key' => [['images:library:0', 'images:file:0', 'media:a.b:file:0'], 'must look like'];
    }

    /** @dataProvider invalidOrders */
    public function testABadOrderIsRefusedWith422BeforeAnythingIsDispatched(array $order, string $message): void
    {
        $a = $this->libraryImage('A');

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        try {
            $this->handler($dispatcher)->handle($this->request([
                'model' => 'target-image',
                'source_image_ids' => [$a],
                'source_image_targets' => ['images'],
                'reference_order' => $order,
            ], ['images' => [$this->upload('f0'), $this->upload('f1')]]));
            self::fail('A bad order must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame(422, $error->getCode());
            self::assertSame('reference_order', $error->param);
            self::assertStringContainsString($message, $error->getMessage());
        }
    }

    public function testAMalformedOrderIsRefusedBeforeAnyLibraryFileIsRead(): void
    {
        $a = $this->libraryImage('A');
        $this->files->expects(self::never())->method('getFileContents');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(UnprocessableEntityException::class);
        $this->handler($dispatcher)->handle($this->request([
            'model' => 'target-image',
            'source_image_ids' => [$a],
            'source_image_targets' => ['images'],
            'reference_order' => ['images:library:zero'],
        ]));
    }

    public function testAnOrderWithWrongBoundsIsRefusedBeforeAnyLibraryFileIsRead(): void
    {
        $a = $this->libraryImage('A');
        $this->files->expects(self::never())->method('getFileContents');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(UnprocessableEntityException::class);
        $this->handler($dispatcher)->handle($this->request([
            'model' => 'target-image',
            'source_image_ids' => [$a],
            'source_image_targets' => ['images'],
            'reference_order' => ['images:library:0', 'images:library:1'],
        ]));
    }

    /** The foreign id answers 404 even when the order is also wrong: the order never hides or reveals an item. */
    public function testAForeignPickAnswers404EvenWithAnOrderOutOfBounds(): void
    {
        $stranger = $this->user('order-stranger-bounds@example.test');
        $foreign = $this->libraryImage('X', $stranger->getCurrentWorkspace(), $stranger, Visibility::PUBLIC);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(NotFoundException::class);
        $this->handler($dispatcher)->handle($this->request([
            'model' => 'target-image',
            'source_image_ids' => [$foreign],
            'source_image_targets' => ['images'],
            'reference_order' => ['images:library:7'],
        ]));
    }

    public function testMoreThanSixtyFourEntriesAreRefused(): void
    {
        $order = array_map(static fn(int $n): string => "images:file:$n", range(0, 64));
        self::assertCount(65, $order);

        try {
            $this->handler($this->neverDispatching())->handle($this->request(
                ['model' => 'target-image', 'reference_order' => $order],
                ['images' => [$this->upload('f0')]],
            ));
            self::fail('A list of 65 entries must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('reference_order', $error->param);
            self::assertStringContainsString('too many', $error->getMessage());
        }
    }

    public function testSixtyFourEntriesAreStillRead(): void
    {
        $order = array_map(static fn(int $n): string => "images:file:$n", range(0, 63));
        $files = array_map(fn(int $n): UploadedFileInterface => $this->upload("f$n"), range(0, 63));

        $cmd = $this->generate(['reference_order' => array_reverse($order)], ['images' => $files]);

        self::assertSame('f63', $this->labels($cmd->params['images'])[0]);
        self::assertCount(64, $cmd->params['images']);
    }

    public function testBothSpellingsOfTheFieldInOneRequestAreRefused(): void
    {
        try {
            $this->handler($this->neverDispatching())->handle($this->request([
                'model' => 'target-image',
                'reference_order' => ['images:file:0'],
                'reference_order[]' => ['images:file:0'],
            ], ['images' => [$this->upload('f0')]]));
            self::fail('Two spellings of the order must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('reference_order', $error->param);
        }
    }

    /** The order of the params decides the `position` of InputMediaStore and the likeness proof hash: it must be main's. */
    public function testZonesKeepTheOrderTheHandlerAlwaysWalkedThem(): void
    {
        $a = $this->libraryImage('A');
        $c = $this->libraryImage('C');

        $ordered = ['reference_order' => ['media:b:file:0', 'media:a:file:0', 'images:file:0', 'images:library:0']];
        foreach ([[], $ordered] as $extra) {
            $cmd = $this->generate([
                'source_image_ids' => [$c, $a],
                'source_image_targets' => ['media:only_library', 'images'],
            ] + $extra, [
                'media_b' => [$this->upload('b0')],
                'media_a' => [$this->upload('a0')],
                'images' => [$this->upload('f0')],
            ]);

            $zones = array_values(array_filter(
                array_keys($cmd->params),
                static fn(string $key): bool => $key === 'images' || str_starts_with($key, 'media_')
            ));
            self::assertSame(['images', 'media_b', 'media_a', 'media_only_library'], $zones);
        }
    }

    /**
     * The project style logo is one more `source_image_ids[]` aimed at images
     * (imagine.js): an order for that zone must list it.
     */
    public function testTheProjectStyleLogoMustBeListedInTheOrder(): void
    {
        $a = $this->libraryImage('A');
        $logo = $this->libraryImage('LOGO');
        $payload = [
            'source_image_ids' => [$a, $logo],
            'source_image_targets' => ['images', 'images'],
        ];
        $files = ['images' => [$this->upload('f0')]];

        $cmd = $this->generate($payload + [
            'reference_order' => ['images:file:0', 'images:library:0', 'images:library:1'],
        ], $files);
        self::assertSame(['f0', 'A', 'LOGO'], $this->labels($cmd->params['images']));

        try {
            $this->handler($this->neverDispatching())->handle($this->request(
                ['model' => 'target-image'] + $payload + ['reference_order' => ['images:file:0', 'images:library:0']],
                $files,
            ));
            self::fail('An order that leaves the logo out must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertStringContainsString('must list every reference', $error->getMessage());
        }
    }

    public function testALegacySourceImageIsNotPartOfTheOrder(): void
    {
        $legacy = $this->libraryImage('LEGACY');
        $a = $this->libraryImage('A');

        $cmd = $this->generate([
            'source_image_id' => $legacy,
            'source_image_ids' => [$a],
            'source_image_targets' => ['images'],
            'reference_order' => ['images:file:0', 'images:library:0'],
        ], ['images' => [$this->upload('f0')]]);

        self::assertSame($legacy, $cmd->params['source_image_id']);
        self::assertSame(['f0', 'A'], $this->labels($cmd->params['images']));
    }

    public function testAnOrderThatIsNotAListOfStringsIsRefused(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(UnprocessableEntityException::class);
        $this->handler($dispatcher)->handle($this->request([
            'model' => 'target-image',
            'reference_order' => [['images:file:0']],
        ], ['images' => [$this->upload('f0')]]));
    }

    public function testAnOrderForARequestWithNoReferencesIsRefused(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(UnprocessableEntityException::class);
        $this->handler($dispatcher)->handle($this->request([
            'model' => 'target-image',
            'reference_order' => ['images:file:0'],
        ]));
    }

    /** @return iterable<string, array{bool}> */
    public static function withOrAndWithoutOrder(): iterable
    {
        yield 'without an order' => [false];
        yield 'with an order' => [true];
    }

    /** @dataProvider withOrAndWithoutOrder */
    public function testALibraryPickFromAnotherWorkspaceIsStillRefused(bool $withOrder): void
    {
        $stranger = $this->user('order-stranger@example.test');
        $foreign = $this->libraryImage('X', $stranger->getCurrentWorkspace(), $stranger, Visibility::PUBLIC);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $this->files->expects(self::never())->method('getFileContents');

        $payload = [
            'model' => 'target-image',
            'source_image_ids' => [$foreign],
            'source_image_targets' => ['images'],
        ];
        if ($withOrder) {
            $payload['reference_order'] = ['images:file:0', 'images:library:0'];
        }

        try {
            $this->handler($dispatcher)->handle($this->request($payload, ['images' => [$this->upload('f0')]]));
            self::fail('A pick from another workspace must be refused.');
        } catch (NotFoundException $error) {
            self::assertSame('source_image_ids', $error->param);
        }
    }

    /** @dataProvider withOrAndWithoutOrder */
    public function testAColleaguesPrivateImageIsStillRefused(bool $withOrder): void
    {
        $owner = $this->user('order-colleague@example.test');
        $this->workspace->addUser($owner);
        $private = $this->libraryImage('P', $this->workspace, $owner, Visibility::PRIVATE);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $payload = [
            'model' => 'target-image',
            'source_image_ids' => [$private],
            'source_image_targets' => ['images'],
        ];
        if ($withOrder) {
            $payload['reference_order'] = ['images:library:0'];
        }

        $this->expectException(NotFoundException::class);
        $this->handler($dispatcher)->handle($this->request($payload));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, list<UploadedFileInterface>> $uploads
     */
    private function generate(array $payload, array $uploads = []): GenerateImageCommand
    {
        $sent = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            function (object $cmd) use (&$sent): never {
                $sent[] = $cmd;
                throw new \OutOfRangeException('stop after dispatch');
            }
        );

        try {
            $this->handler($dispatcher)->handle($this->request(['model' => 'target-image'] + $payload, $uploads));
        } catch (\OutOfRangeException) {
        }

        self::assertCount(1, $sent, 'the command reaches the dispatcher');

        return $sent[0];
    }

    private function neverDispatching(): Dispatcher
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        return $dispatcher;
    }

    private function handler(Dispatcher $dispatcher): ImagesApi
    {
        $validator = $this->createStub(Validator::class);
        $repo = $this->createStub(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')->willReturnCallback(
            fn(Id $id): ImageEntity => $this->library[(string) $id] ?? throw new LibraryItemNotFoundException($id)
        );

        return new ImagesApi(
            $validator,
            $dispatcher,
            $repo,
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->files,
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            new PresetRequestComposer(),
        );
    }

    /** @param array<string, list<UploadedFileInterface>> $uploads */
    private function request(array $payload, array $uploads = []): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $this->workspace)
            ->withAttribute(UserEntity::class, $this->user)
            ->withParsedBody($payload)
            ->withUploadedFiles($uploads);
    }

    /** A library image whose file carries $label; returns its id. */
    private function libraryImage(
        string $label,
        ?WorkspaceEntity $workspace = null,
        ?UserEntity $owner = null,
        Visibility $visibility = Visibility::PRIVATE,
    ): string {
        $item = new ImageEntity(
            $workspace ?? $this->workspace,
            $owner ?? $this->user,
            new Model('source-image'),
            visibility: $visibility,
        );
        $key = 'ws/' . $label . '.png';
        $this->contents[$key] = $label;
        $item->setOutputFile(new ImageFileEntity(
            new Storage('external'),
            new ObjectKey($key),
            new Url('https://cdn.test/' . $label . '.png'),
            new Size(100),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));
        $this->library[(string) $item->getId()] = $item;

        return (string) $item->getId();
    }

    private function upload(string $label): UploadedFileInterface
    {
        $bytes = base64_decode(self::PNG) . $label;

        return (new UploadedFileFactory())->createUploadedFile(
            (new StreamFactory())->createStream($bytes),
            strlen($bytes),
            UPLOAD_ERR_OK,
            $label . '.png',
            'image/png',
        );
    }

    /**
     * @param list<UploadedFileInterface> $files
     * @return list<string> the label each file carries, in the order the model gets them
     */
    private function labels(array $files): array
    {
        $prefix = strlen(base64_decode(self::PNG));

        return array_map(
            static fn(UploadedFileInterface $file): string => substr((string) $file->getStream(), $prefix),
            $files
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Order'), new LastName('Tester'));
    }
}
