<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Dispatcher;
use Easy\Router\Mapper\AttributeMapper;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Microsoft\ApplySharePointTreeRequestHandler;
use Presentation\RequestHandlers\Api\Microsoft\EnableMicrosoftDelegatedWriteRequestHandler;
use Presentation\RequestHandlers\Api\Microsoft\FileLibraryItemRequestHandler;
use Presentation\RequestHandlers\Api\Microsoft\ListFilingTargetsRequestHandler;
use Presentation\RequestHandlers\Api\Microsoft\PreviewSharePointTreeRequestHandler;
use Presentation\RequestHandlers\Api\Microsoft\ReadSharePointTreeRequestHandler;
use Presentation\RequestHandlers\Api\Microsoft\ReadWorkFolderBindingRequestHandler;
use Presentation\RequestHandlers\Api\Microsoft\ReadAxBrainOverviewRequestHandler;
use Presentation\RequestHandlers\Api\Microsoft\UnselectSharePointDriveRequestHandler;
use Presentation\RequestHandlers\App\Workspace\AxBrainSettingsView;
use Presentation\RequestHandlers\App\Workspace\AxBrainTreeView;
use Presentation\RequestHandlers\App\Workspace\MicrosoftWorkspaceView;
use Psr\Container\ContainerInterface;
use ReflectionClass;

final class MicrosoftWorkspaceViewRoutingTest extends TestCase
{
    public function testMicrosoftWorkspaceRoutesAreMappedAtTheirCanonicalPaths(): void
    {
        $dispatcher = new Dispatcher($this->container());
        $mapper = new AttributeMapper();
        $sourceDirectory = dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers';
        $mapper->addPath($sourceDirectory . '/App/Workspace');
        $mapper->addPath($sourceDirectory . '/Api/Microsoft');
        $mapper->disableCaching();
        $dispatcher->pushMapper($mapper);

        $request = new ServerRequest(
            [],
            [],
            'http://127.0.0.1/app/workspace/microsoft',
            'GET',
        );

        self::assertInstanceOf(
            MicrosoftWorkspaceView::class,
            $dispatcher->dispatch($request)->getRequestHandler(),
        );

        // AX Brain › Settings (lot 1) and its overview API.
        $request = new ServerRequest([], [], 'http://127.0.0.1/app/workspace/ax-brain', 'GET');
        self::assertInstanceOf(AxBrainSettingsView::class, $dispatcher->dispatch($request)->getRequestHandler());
        $request = new ServerRequest(
            [],
            [],
            'https://avatawork.localhost/api/workspaces/019f50c7-4ab7-713a-8f0f-5938eed88492/microsoft/ax-brain',
            'GET',
        );
        self::assertInstanceOf(ReadAxBrainOverviewRequestHandler::class, $dispatcher->dispatch($request)->getRequestHandler());

        // Several libraries per site (lot 2): a library can be left.
        $request = new ServerRequest(
            [],
            [],
            'https://avatawork.localhost/api/workspaces/019f50c7-4ab7-713a-8f0f-5938eed88492/microsoft/sites/'
                . '01a03834-0404-737c-89a9-6678bbdc1eb2/drives/019f50c7-4ab7-713a-8f0f-5938eed88493',
            RequestMethod::DELETE->value,
        );
        self::assertInstanceOf(UnselectSharePointDriveRequestHandler::class, $dispatcher->dispatch($request)->getRequestHandler());

        // Associate the folder tree (lot 3): the page, the tree, the preview and the run.
        $request = new ServerRequest([], [], 'http://127.0.0.1/app/workspace/ax-brain/tree?drive=x', 'GET');
        self::assertInstanceOf(AxBrainTreeView::class, $dispatcher->dispatch($request)->getRequestHandler());
        $drive = 'https://avatawork.localhost/api/workspaces/019f50c7-4ab7-713a-8f0f-5938eed88492/microsoft/drives/'
            . '019f50c7-4ab7-713a-8f0f-5938eed88493/tree';
        $request = new ServerRequest([], [], $drive, 'GET');
        self::assertInstanceOf(ReadSharePointTreeRequestHandler::class, $dispatcher->dispatch($request)->getRequestHandler());
        $request = new ServerRequest([], [], $drive . '/preview', RequestMethod::POST->value);
        self::assertInstanceOf(PreviewSharePointTreeRequestHandler::class, $dispatcher->dispatch($request)->getRequestHandler());
        $request = new ServerRequest([], [], $drive . '/apply', RequestMethod::POST->value);
        self::assertInstanceOf(ApplySharePointTreeRequestHandler::class, $dispatcher->dispatch($request)->getRequestHandler());

        // Live files in the folder (lot 5): the binding of a work folder.
        $request = new ServerRequest(
            [],
            [],
            'https://avatawork.localhost/api/workspaces/019f50c7-4ab7-713a-8f0f-5938eed88492/microsoft/work-folders/'
                . '019f50c7-4ab7-713a-8f0f-5938eed88493/binding',
            'GET',
        );
        self::assertInstanceOf(
            ReadWorkFolderBindingRequestHandler::class,
            $dispatcher->dispatch($request)->getRequestHandler(),
        );

        // « Ranger dans SharePoint » (lot 6): the send and the folders it can go to.
        $base = 'https://avatawork.localhost/api/workspaces/019f50c7-4ab7-713a-8f0f-5938eed88492/microsoft';
        $request = new ServerRequest([], [], $base . '/library/019f50c7-4ab7-713a-8f0f-5938eed88493/file', RequestMethod::POST->value);
        self::assertInstanceOf(FileLibraryItemRequestHandler::class, $dispatcher->dispatch($request)->getRequestHandler());
        $request = new ServerRequest([], [], $base . '/filing-targets', 'GET');
        self::assertInstanceOf(
            ListFilingTargetsRequestHandler::class,
            $dispatcher->dispatch($request)->getRequestHandler(),
        );

        $request = new ServerRequest(
            [],
            [],
            'https://avatawork.localhost/api/workspaces/'
                . '019f50c7-4ab7-713a-8f0f-5938eed88492/microsoft/connections/'
                . '01a03834-0404-737c-89a9-6678bbdc1eb2/grants/'
                . '019f50c7-4ab7-713a-8f0f-5938eed88493/enable-write',
            RequestMethod::POST->value,
        );

        self::assertInstanceOf(
            EnableMicrosoftDelegatedWriteRequestHandler::class,
            $dispatcher->dispatch($request)->getRequestHandler(),
        );
    }

    private function container(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): object
            {
                return (new ReflectionClass($id))->newInstanceWithoutConstructor();
            }

            public function has(string $id): bool
            {
                return class_exists($id);
            }
        };
    }
}
