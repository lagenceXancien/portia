<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\AccessGrantManager;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Infrastructure\AccessResourceResolver;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * « Qui voit ce dossier ? › Seulement certaines personnes » (« Projets », decision 5, 18/11): a folder inside a
 * project is reserved, so what is shared above it stops there. The people chosen get the folder itself first; who
 * reserves it keeps it even without owning anything above. « Comme le projet » lifts it.
 */
#[Route(path: '/[:resource_type]/[uuid:resource_id]/restriction', method: RequestMethod::PUT)]
final class PutResourceRestrictionRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private AccessGrantManager $manager,
        private UserRepositoryInterface $users,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$user, $folder, $type] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
            AccessCapability::SHARE,
        );
        if (!$folder instanceof WorkFolderEntity || $folder->getParent() === null) {
            throw new ValidationException(__('Only a folder inside a project can be reserved to certain people.'), 'restricted');
        }
        $payload = (array) $request->getParsedBody();
        $restricted = filter_var($payload['restricted'] ?? false, FILTER_VALIDATE_BOOL);

        if ($restricted) {
            foreach ((array) ($payload['members'] ?? []) as $member) {
                $member = (array) $member;
                try {
                    $person = $this->users->ofId(new Id((string) ($member['id'] ?? '')));
                    $role = AccessRole::tryFrom(strtolower((string) ($member['role'] ?? ''))) ?? AccessRole::VIEWER;
                    $this->manager->setUserGrant($user, $folder, $person, $role->level() > AccessRole::MANAGER->level() ? AccessRole::MANAGER : $role, type: $type);
                } catch (\Throwable) {
                    // Someone who left the workspace, or a role the folder does not take: the others still get it.
                }
            }
            if (!$this->ownsFromAbove($folder, $user)) {
                $this->manager->setUserGrant($user, $folder, $user, AccessRole::MANAGER, type: $type);
            }
        }
        $folder->restrict($restricted);
        $this->em->flush();
        $this->access->invalidateCache();

        return new JsonResponse(['object' => 'resource_restriction', 'restricted' => $restricted]);
    }

    /** The owner of the folder or of one above it still sees a reserved folder. */
    private function ownsFromAbove(WorkFolderEntity $folder, UserEntity $user): bool
    {
        foreach ([$folder, ...$folder->getAncestors()] as $one) {
            if ($one->getOwner()?->getId()->equals($user->getId())) {
                return true;
            }
        }

        return false;
    }
}
