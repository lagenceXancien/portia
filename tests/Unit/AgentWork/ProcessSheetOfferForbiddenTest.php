<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\ProcessSheet;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Missions\ProcessSheetRequestHandler;
use Presentation\Services\ActionWording;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Every Chat home asks for the offer: in a personal space the answer is « none », not an error in the console. */
final class ProcessSheetOfferForbiddenTest extends TestCase
{
    public function testAPersonalSpaceReadsNoOfferButMayNotWrite(): void
    {
        $workspace = $this->createStub(WorkspaceEntity::class);
        $workspace->method('isShared')->willReturn(false);
        $user = $this->createStub(UserEntity::class);
        $handler = new ProcessSheetRequestHandler(
            (new ReflectionClass(ProcessSheet::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(ActionWording::class))->newInstanceWithoutConstructor(),
        );
        $with = function (string $method) use ($workspace, $user): ServerRequestInterface {
            $request = $this->createStub(ServerRequestInterface::class);
            $request->method('getMethod')->willReturn($method);
            $request->method('getAttribute')->willReturnCallback(
                fn (string $name) => [WorkspaceEntity::class => $workspace, UserEntity::class => $user][$name] ?? null
            );

            return $request;
        };

        $read = $handler->handle($with('GET'));
        self::assertSame(200, $read->getStatusCode());
        self::assertSame(['offer' => null], json_decode((string) $read->getBody(), true));
        self::assertSame(403, $handler->handle($with('POST'))->getStatusCode());
    }
}
