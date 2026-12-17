<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Companion;

use Companion\Infrastructure\CompanionStore;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Middlewares\LocaleMiddleware;
use Presentation\RequestHandlers\Api\Editor\CreateEditorDocumentRequestHandler;
use Presentation\RequestHandlers\Api\Library\CreateImageRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Services\EditorFileImport;
use Psr\Http\Message\ResponseInterface;
use Laminas\Diactoros\UploadedFile;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Status;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Where a linked computer sends the file of an import (« Importer » in a project's computer folder, PR 3). The file
 * never travels in a result, capped at 300 KB: it comes here, multipart, with the computer's token, once per action.
 * It is then filed the way a file dropped on the project is, as the person who clicked and with their rights: a
 * document becomes a page of the project, an image or a video goes to its library.
 *
 * Portia ends the action itself, done or failed: the result the computer posts afterwards finds it finished.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the device's token, the person, and the two handlers a project files with
 */
#[Middleware(ExceptionMiddleware::class)]
#[Middleware(LocaleMiddleware::class)]
#[Route(path: '/api/companion/actions/[uuid:id]/file', method: RequestMethod::POST)]
final class CompanionImportRequestHandler implements RequestHandlerInterface
{
    public const IMAGES = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    public const VIDEOS = ['mp4', 'mov', 'webm', 'm4v', 'avi', 'mkv'];

    /** The type a browser gives each file a project takes. */
    private const TYPES = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'm4v' => 'video/x-m4v',
        'avi' => 'video/x-msvideo', 'mkv' => 'video/x-matroska',
        'pdf' => 'application/pdf', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'odt' => 'application/vnd.oasis.opendocument.text', 'txt' => 'text/plain', 'md' => 'text/markdown',
        'markdown' => 'text/markdown', 'html' => 'text/html', 'htm' => 'text/html',
    ];

    /** The cap when PHP sets none: the recette's, since a project's library reads a file whole into memory. */
    private const UNLIMITED_BYTES = 200 * 1024 * 1024;

    /** Room left in the request for the multipart envelope around the file. */
    private const ENVELOPE_BYTES = 64 * 1024;

    public function __construct(
        private CompanionStore $store,
        private Dispatcher $dispatcher,
        private CreateEditorDocumentRequestHandler $documents,
        private CreateImageRequestHandler $media,
        private ExceptionMiddleware $errors,
        private EntityManagerInterface $entities,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Where a file of this name goes, and the most it may weigh; null when a project takes no such file. A document
     * keeps the page's own cap; an image or a video takes what this server accepts in one request (decision of 16/12:
     * the limit nginx is given, which PHP is given beside it: 100 MB locally, 200 MB on the recette).
     *
     * @return null|array{target:string,max_bytes:int}
     */
    public static function import(string $name, ?int $serverLimit = null): ?array
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            in_array($extension, EditorFileImport::EXTENSIONS, true) => ['target' => 'document', 'max_bytes' => EditorFileImport::MAX_BYTES],
            in_array($extension, self::IMAGES, true) => ['target' => 'images', 'max_bytes' => $serverLimit ?? self::serverLimit()],
            in_array($extension, self::VIDEOS, true) => ['target' => 'videos', 'max_bytes' => $serverLimit ?? self::serverLimit()],
            default => null,
        };
    }

    /** The largest file one request can carry here: the smaller of PHP's two limits, less the multipart envelope. */
    public static function serverLimit(?string $uploadMax = null, ?string $postMax = null): int
    {
        $upload = self::bytes($uploadMax ?? (string) ini_get('upload_max_filesize'));
        $post = self::bytes($postMax ?? (string) ini_get('post_max_size')) - self::ENVELOPE_BYTES;

        return max(0, min($upload, $post));
    }

    /** `100M`, `2G`, `512K` or a plain number of bytes, as php.ini writes them; 0 or less (no limit) is 200 MB. */
    private static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;
        $unit = strtolower(substr($value, -1));
        if ($number <= 0) {
            return self::UNLIMITED_BYTES;
        }

        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $noStore = ['Cache-Control' => 'no-store'];
        $token = preg_match('/\ABearer[ \t]+(\S+)\z/Di', $request->getHeaderLine('Authorization'), $match) === 1 ? $match[1] : '';
        $device = $this->store->deviceByToken($token);
        if ($device === null) {
            return new JsonResponse(['message' => 'This computer is no longer linked.'], StatusCode::UNAUTHORIZED, $noStore);
        }

        $actionId = (string) $request->getAttribute('id');
        $file = $request->getUploadedFiles()['file'] ?? null;
        // No file at all: the request was larger than this server takes (PHP then drops the whole body).
        $name = $file instanceof UploadedFileInterface ? (string) $file->getClientFilename() : null;
        $action = match ($taken = $this->store->takeImport($device, $actionId, $name)) {
            'not_found' => new JsonResponse(['message' => 'Import not found.'], StatusCode::NOT_FOUND, $noStore),
            'not_waiting' => new JsonResponse(['message' => 'This import is not waiting for a file.'], StatusCode::CONFLICT, $noStore),
            'wrong_name' => $this->fail($device, $actionId, StatusCode::UNPROCESSABLE_ENTITY, 'Ce n\'est pas le fichier demandé.'),
            default => $taken,
        };
        if ($action instanceof ResponseInterface) {
            return $action;
        }
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            return $this->fail($device, $actionId, StatusCode::PAYLOAD_TOO_LARGE, 'Le fichier n\'est pas arrivé en entier : il dépasse peut-être ce que ce serveur accepte.');
        }
        $name = (string) $name;
        if ((int) $file->getSize() > (int) ($action['params']['max_bytes'] ?? 0)) {
            return $this->fail($device, $actionId, StatusCode::PAYLOAD_TOO_LARGE, 'Ce fichier est trop volumineux pour être importé.');
        }
        $person = $this->person($action);
        if ($person === null) {
            return $this->fail($device, $actionId, StatusCode::FORBIDDEN, 'Ce compte ne peut plus importer dans ce projet.');
        }

        $response = $this->file($request, $person, $action['params'], $file, $name);
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() >= 400 || !is_array($data)) {
            $why = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : 'Portia n\'a pas pu ranger ce fichier.';

            return $this->fail($device, $actionId, StatusCode::tryFrom($response->getStatusCode()) ?? StatusCode::INTERNAL_SERVER_ERROR, $why);
        }

        // Stored before the action says done: the page reads the project's items as soon as it learns it.
        $this->entities->flush();
        $output = ['target' => $action['params']['target'], 'id' => is_string($data['id'] ?? null) ? $data['id'] : null, 'name' => $name];
        if (!$this->store->finish($device, $actionId, 'done', $output, null)) {
            // Given up meanwhile (past its 7 minutes): the page was told it failed, yet the file is in the project.
            $this->logger->warning('Companion import filed after it was given up', ['action' => $actionId, 'item' => $output['id']]);

            return new JsonResponse(['message' => 'This import was given up before it was filed.'], StatusCode::CONFLICT, $noStore);
        }

        return new JsonResponse($output, StatusCode::CREATED, $noStore);
    }

    /**
     * Who clicked « Importer », and in which workspace; null when they can no longer import there (suspended, or no
     * longer a member).
     *
     * @param array{user_id:string,workspace_id:string} $action
     * @return null|array{0:UserEntity,1:WorkspaceEntity}
     */
    private function person(array $action): ?array
    {
        try {
            $user = $this->dispatcher->dispatch(new ReadUserCommand(Uuid::fromBytes($action['user_id'])->toString()));
            $workspace = $this->dispatcher->dispatch(new ReadWorkspaceCommand(Uuid::fromBytes($action['workspace_id'])->toString()));
        } catch (Throwable) {
            return null;
        }

        return $user instanceof UserEntity && $workspace instanceof WorkspaceEntity
            && $user->getStatus() === Status::ACTIVE && $workspace->hasUser($user)
            ? [$user, $workspace]
            : null;
    }

    /**
     * Files it the way a file dropped on the project is, through the same handler and its checks, as that person.
     *
     * @param array{0:UserEntity,1:WorkspaceEntity} $person
     * @param array<string,mixed> $params the import's
     */
    private function file(ServerRequestInterface $request, array $person, array $params, UploadedFileInterface $file, string $name): ResponseInterface
    {
        $target = (string) ($params['target'] ?? '');
        // Its type said by Portia from its name, as a browser says it: what the computer claims is not read.
        $type = self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        $filed = $request
            ->withAttribute(UserEntity::class, $person[0])
            ->withAttribute(WorkspaceEntity::class, $person[1])
            ->withUploadedFiles(['file' => new UploadedFile($file->getStream(), $file->getSize(), UPLOAD_ERR_OK, $name, $type)]);
        $project = ['work_folder_id' => (string) ($params['work_folder_id'] ?? '')];

        // The library's checks read PHP's own upload, not the request's (Validator::validateRequest): it holds the
        // type the computer sent, none (seen 16/12, a PNG refused). Portia's is put there while it is filed.
        $sent = $_FILES['file'] ?? null;
        if (is_array($sent)) {
            $_FILES['file'] = ['name' => $name, 'type' => $type] + $sent;
        }
        try {
            return $target === 'document'
                ? $this->errors->process($filed->withParsedBody(['title' => (string) preg_replace('/\.[^.]+$/', '', $name)] + $project), $this->documents)
                : $this->errors->process($filed->withAttribute('type', $target)->withParsedBody($project), $this->media);
        } finally {
            if (is_array($sent)) {
                $_FILES['file'] = $sent;
            }
        }
    }

    /** The import ends failed, with why: the page says it, and the computer's own result finds it finished. */
    private function fail(array $device, string $actionId, StatusCode $status, string $why): ResponseInterface
    {
        $this->store->finish($device, $actionId, 'failed', null, $why);

        return new JsonResponse(['message' => $why], $status, ['Cache-Control' => 'no-store']);
    }
}
