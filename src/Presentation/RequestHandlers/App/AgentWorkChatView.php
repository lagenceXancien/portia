<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use AgentWork\Application\MissionPlans;
use AgentWork\Infrastructure\Chat\WorkflowThread;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * An Agent at work on a project, followed from « À faire » (Yves, 22/11): whoever launched it goes back to their
 * conversation; anyone else who reads the project to one of their own, in the project, where the Chat says where
 * the Agent stands and answers the rest. Told again when the plan has moved since.
 */
#[Route(path: '/agents/works/[uuid:id]/chat', method: RequestMethod::GET)]
class AgentWorkChatView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public const THREAD = 'agent_thread';

    public function __construct(
        private MissionStore $store,
        private MissionPlans $plans,
        private WorkflowThread $threads,
        private WorkFolderRepositoryInterface $folders,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $ws = (string) $workspace->getId();
        try {
            $mission = $this->store->get((string) $request->getAttribute('id'), $ws);
            $folder = $this->folders->ofId(new Id(MissionPlans::folderOf($mission)));
        } catch (Throwable) {
            return new RedirectResponse('/app/chat');
        }
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $folder);

        $personId = (string) $user->getId();
        $launched = (string) ($mission['payload']['conversation_id'] ?? '');
        if ($personId === (string) $mission['owner_id'] && $launched !== '' && $this->threads->isOf($launched, $user)) {
            return new RedirectResponse('/app/chat/' . $launched);
        }

        try {
            $kept = $this->store->byKey(self::THREAD, $ws, $mission['id'] . ':' . $personId);
            $conversationId = (string) ($kept['payload']['conversation_id'] ?? '');
            $mine = $conversationId !== '' && $this->threads->isOf($conversationId, $user);
            $agent = (string) ($mission['payload']['configuration']['agent_label'] ?? 'Agent');
            $plan = $this->plans->of((string) $mission['id'], $ws);
            $moved = (int) ($plan['updated_at'] ?? 0);
            if (!$mine || $moved > (int) ($kept['payload']['told_at'] ?? 0)) {
                $conversationId = $this->threads->answer(
                    $mine ? $conversationId : null,
                    __('Agent') . ' · ' . $agent,
                    __('Where does the Agent :name stand?', [':name' => $agent]),
                    $this->said($agent, $plan, (string) $mission['owner_id']),
                    $folder,
                    $user,
                );
                $payload = ['conversation_id' => $conversationId, 'told_at' => $moved];
                if ($kept === null) {
                    $this->store->create(self::THREAD, $ws, $personId, $mission['id'] . ':' . $personId, $payload, (string) $mission['id'], 'done');
                } else {
                    $kept['payload'] = $payload;
                    $this->store->save($kept);
                }
            }
        } catch (Throwable $error) {
            error_log('agent work ' . $mission['id'] . ' chat: ' . $error->getMessage());

            return new RedirectResponse('/app/work-folders/' . $folder->getId() . '?tab=todo');
        }

        return new RedirectResponse('/app/chat/' . $conversationId);
    }

    /** What the Chat says: who it works for, and its plan when it wrote one. */
    private function said(string $agent, ?array $plan, string $ownerId): string
    {
        $owner = $this->em->find(UserEntity::class, new Id($ownerId));
        $person = $owner instanceof UserEntity ? trim($owner->getFirstName()->value . ' ' . $owner->getLastName()->value) : '—';
        if (($plan['steps'] ?? []) === []) {
            return __('The Agent :name works on this project for :person.', [':name' => $agent, ':person' => $person]);
        }
        $done = count(array_filter($plan['steps'], static fn (array $step): bool => in_array($step['status'], ['done', 'skipped'], true)));

        return __('The Agent :name works on this project for :person: :done of :total steps.', [
            ':name' => $agent, ':person' => $person, ':done' => $done, ':total' => count($plan['steps']),
        ]) . "\n\n" . MissionPlans::lines($plan);
    }
}
