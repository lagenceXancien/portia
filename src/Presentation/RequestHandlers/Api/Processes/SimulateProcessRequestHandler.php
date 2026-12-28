<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\ProcessSheet;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessSimulation;
use Presentation\Services\ProcessTrialCase;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Tries a sheet before anything of it is made (lot D2, 28/12): nothing is saved, sent, planned or paid for. Open to
 * whoever may make processes, read under their rights at each call; the answer is only theirs.
 */
#[Route(path: '/dry-run-preview', method: RequestMethod::POST)]
final class SimulateProcessRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    private const MAX_GIVEN = 200;
    private const MAX_TURNS = 20;
    private const MAX_VALUE = 5000;

    public function __construct(private ProcessSheet $sheets, private ProcessSimulation $simulation)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        if (!$this->sheets->mayMake($workspace, $user)) {
            throw new HttpException(message: ProcessSheet::refusal(), statusCode: StatusCode::FORBIDDEN);
        }
        $input = (array) json_decode((string) json_encode($request->getParsedBody() ?? []), true);
        try {
            return new JsonResponse($this->simulation->simulate(
                $workspace,
                $user,
                $this->sheets->draft($workspace, $user, (array) ($input['sheet'] ?? [])),
                self::given($input['values'] ?? null),
                self::given($input['ends'] ?? null),
                is_string($input['from'] ?? null) ? $input['from'] : ProcessTrialCase::SUCCESS,
            ));
        } catch (ValidationException $error) {
            $message = $error->getMessage();
        } catch (MissionException $error) {
            $message = $error->detail ?? __('This sheet cannot be tried yet.');
        }

        return new JsonResponse(
            ['code' => 'process_sheet_invalid', 'message' => $message],
            StatusCode::UNPROCESSABLE_ENTITY,
        );
    }

    /** @return array<string,string|list<string>> by name or by block: one for every turn, or one for each */
    private static function given(mixed $input): array
    {
        $short = static fn (mixed $one): string => is_scalar($one) ? mb_substr((string) $one, 0, self::MAX_VALUE) : '';

        return array_map(
            static fn (mixed $one): string|array => is_array($one)
                ? array_map($short, array_slice(array_values($one), 0, self::MAX_TURNS))
                : $short($one),
            array_slice((array) $input, 0, self::MAX_GIVEN, true),
        );
    }
}
