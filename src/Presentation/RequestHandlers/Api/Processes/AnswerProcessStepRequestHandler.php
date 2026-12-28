<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A run's step answered (trou n°13): « approve » or « refuse » with its reason on an approval,
 * « choose » an answer of a choice, « designate » a person (05/11), or « cancel » for the whole run,
 * by whoever launched it or a manager.
 */
#[Route(
    path: '/runs/[uuid:id]/[advance|approve|refuse|choose|designate|share|client|present|skip|ask|unask|add|fill'
        . '|cancel|resume|resume_from|give|retry|pass|grant|reassign:action]',
    method: RequestMethod::POST,
)]
final class AnswerProcessStepRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessRuns $runs,
        private WorkFolderRepositoryInterface $folders,
        private ?\Presentation\Services\ProcessMailSender $mails = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $run = $this->runs->get((string) $request->getAttribute('id'), (string) $workspace->getId());
        $folder = $this->folders->ofId(new Id($run['payload']['folder_id']));
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $folder);
        $body = (array) $request->getParsedBody();
        $action = (string) $request->getAttribute('action');
        if ($action === 'cancel') {
            $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);

            return new JsonResponse($this->runs->view($this->runs->cancel($run)));
        }
        if ($action === 'advance') {
            // Its Agent has just finished under the eyes of whoever watches (18/12): the run takes the step up
            // now, not at the scheduler's next minute. Two rounds at once: the first one wins, the other reads.
            try {
                $run = $run['status'] === 'active' ? $this->runs->advance($run) : $run;
            } catch (\Throwable) {
                $run = $this->runs->get((string) $run['id'], (string) $run['workspace_id']);
            }

            return new JsonResponse($this->runs->view($run));
        }
        if ($action === 'resume') {
            // A run paused with its project in the trash (18/12): resumed by hand, once the project is back.
            $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);
            if ($folder->isTrashed()) {
                throw new ValidationException(__('Restore the project first.'), 'id');
            }

            return new JsonResponse($this->runs->view($this->runs->resume($run, $user)));
        }
        $nodeId = (string) ($body['node'] ?? '');
        if ($action === 'fill') {
            // The answers of an « Ask » step (08/11), by whoever may work in the folder.
            $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);
            $run = $this->runs->fill($run, $nodeId, $user, (array) ($body['answers'] ?? []));

            return new JsonResponse($this->runs->view($run));
        }
        if ($action === 'add') {
            // A step added to this folder's run only (08/11), by whoever may work in the folder.
            $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);
            $run = $this->runs->addStep(
                $run,
                $nodeId,
                $user,
                (string) ($body['label'] ?? ''),
                ($body['who'] ?? '') === 'me',
                (int) ($body['due_days'] ?? 0),
            );

            return new JsonResponse($this->runs->view($run));
        }
        if (in_array($action, ['retry', 'pass'], true)) {
            // A stopped step (verrou 6, 08/12): tried again or passed, by whoever may work in the folder.
            $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);

            return new JsonResponse($this->runs->view($this->runs->unblock($run, $nodeId, $user, $action === 'retry')));
        }
        if (in_array($action, ['resume_from', 'give'], true)) {
            // An action stopped for a value (28/12): back to the step that gives it, or the value written by hand.
            $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);
            $run = $action === 'give'
                ? $this->runs->giveValue(
                    $run,
                    $nodeId,
                    $user,
                    is_scalar($body['value'] ?? null) ? (string) $body['value'] : '',
                )
                : $this->runs->resumeFrom($run, $nodeId, $user);

            return new JsonResponse($this->runs->view($run));
        }
        if ($action === 'grant') {
            $userIds = array_values(array_filter(array_map('strval', (array) ($body['user_ids'] ?? []))));

            return new JsonResponse($this->runs->view($this->runs->grantAccess($run, $nodeId, $user, $userIds)));
        }
        if ($action === 'reassign') {
            $step = (array) ($run['payload']['steps'][$nodeId] ?? []);
            $assigned = in_array((string) $user->getId(), (array) ($step['assignees'] ?? [$step['assignee'] ?? null]), true);
            $launcher = (string) ($run['payload']['launcher_id'] ?? '') === (string) $user->getId();
            if (!$assigned && !$launcher) {
                $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);
            }
            $person = (string) ($body['person'] ?? '');

            return new JsonResponse($this->runs->view($this->runs->reassign($run, $nodeId, $user, $person)));
        }
        if (in_array($action, ['skip', 'ask', 'unask'], true)) {
            // Optional and on-demand steps (08/11): by whoever may work in the folder.
            $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);
            $run = $action === 'skip'
                ? $this->runs->skip($run, $nodeId, $user)
                : $this->runs->ask($run, $nodeId, $action === 'ask');

            return new JsonResponse($this->runs->view($run));
        }
        if ($action === 'client') {
            // The client's answer received outside Portia (08/11): by the step's assignee, launcher, or folder editor.
            $step = $run['payload']['steps'][$nodeId] ?? [];
            $userId = (string) $user->getId();
            $assigned = in_array($userId, (array) ($step['assignees'] ?? [$step['assignee'] ?? null]), true)
                || ($run['payload']['launcher_id'] ?? '') === $userId;
            if (!$assigned) {
                $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);
            }
            $answer = is_string($body['answer'] ?? null) ? $body['answer'] : '';
            $run = $this->runs->clientAnswered($run, $nodeId, $user, $answer, (string) ($body['note'] ?? ''));

            return new JsonResponse($this->runs->view($run));
        }
        if ($action === 'present') {
            // A presentation delivered live in a meeting (08/12): date + optional note from the step's task.
            $run = $this->runs->presentedLive($run, $nodeId, $user, (string) ($body['date'] ?? ''), (string) ($body['note'] ?? ''));

            return new JsonResponse($this->runs->view($run));
        }
        if ($action === 'choose') {
            $option = (int) ($body['option'] ?? -1);
            $run = $this->runs->choose($run, $nodeId, $user, $option, (string) ($body['reason'] ?? ''));

            return new JsonResponse($this->runs->view($run));
        }
        if ($action === 'share') {
            // « Share out » (11/11): the tasks handed to people chosen on the way.
            $rows = json_decode((string) json_encode($body['tasks'] ?? []), true);
            $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
            $run = $this->runs->share($run, $nodeId, $user, $rows, filter_var($body['wait'] ?? true, FILTER_VALIDATE_BOOL));

            return new JsonResponse($this->runs->view($run));
        }
        if ($action === 'designate') {
            $person = (string) ($body['person'] ?? '');
            $run = $this->runs->designate($run, $nodeId, $user, $person, (string) ($body['reason'] ?? ''));

            return new JsonResponse($this->runs->view($run));
        }
        // An approval that shows a mail (lot 2, 15/11): « Send » sends it first, as corrected, from the approver's
        // Outlook; the step is approved only once it is sent.
        $prepared = $action === 'approve' ? $this->runs->approvalMail($run, $nodeId, $user) : null;
        if ($prepared !== null && $this->mails !== null) {
            // Never sent unseen: only the screen that showed the mail sends it back with « Send ».
            if (!isset($body['mail'])) {
                throw new ValidationException(__('Open the task to read the mail before sending it.'), 'mail');
            }
            $mail = \Presentation\Services\ProcessMailSender::edited(json_decode((string) json_encode($body['mail'] ?? null), true), $prepared);
            $this->mails->send($user, $workspace, $mail);
            $run = $this->runs->decide($run, $nodeId, $user, true, (string) ($body['reason'] ?? ''), $mail);

            return new JsonResponse($this->runs->view($run));
        }
        $run = $this->runs->decide($run, $nodeId, $user, $action === 'approve', (string) ($body['reason'] ?? ''));

        return new JsonResponse($this->runs->view($run));
    }
}
