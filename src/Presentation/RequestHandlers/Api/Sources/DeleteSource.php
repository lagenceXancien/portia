<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Sources;

use Dataset\Application\Commands\DeleteDataUnitCommand;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\SourceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Shared\Domain\ValueObjects\Id;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteSource extends SourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private SourceAccessControl $ac,
        private Dispatcher $dispatcher,
        private DataUnitRepositoryInterface $sources,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        $id = $request->getAttribute('id');

        if ($this->sources->isInUse(new Id($id))) {
            throw new HttpException(
                'source_in_use',
                StatusCode::CONFLICT,
                'id'
            );
        }

        try {
            $cmd = new DeleteDataUnitCommand($id);
            $this->dispatcher->dispatch($cmd);
        } catch (DataUnitNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        }

        return new EmptyResponse();
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::DELETE,
            $user,
            $req->getAttribute('id')
        );
    }
}
