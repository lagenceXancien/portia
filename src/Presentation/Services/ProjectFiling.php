<?php

declare(strict_types=1);

namespace Presentation\Services;

use Access\Application\Services\WorkFolderLinkAccessService;
use AgentWork\Application\MissionSourceEvents;
use Ai\Application\Services\ChatCreationFiler;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One way to put a creation in a project (lot 2 of « Projets », 18/11). The item's folder (the column that rights
 * and credits read) and its link (what the Agents, the brand kit and the Routines read) always move together:
 * a Studio files what it makes in the project chosen on its page, the way the Chat does, and « Ranger » in the
 * Library moves an item with its link.
 */
final class ProjectFiling
{
    use AuthorizesWorkFolderAccess;

    public const FIELD = 'work_folder_id';
    /** « Avec le style du projet » (lot 8): sent by a Studio when it is on. */
    public const STYLE_FIELD = 'project_style';

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderLinkRepositoryInterface $links,
        private EntityManagerInterface $em,
        private ?WorkFolderLinkAccessService $linkAccess = null,
        private ?MissionSourceEvents $events = null,
    ) {
    }

    /**
     * The project a Studio request names, which the account may add to; null when it names none. Read and checked
     * before anything is generated; the Studio keeps the field out of the model's input.
     */
    public function folder(ServerRequestInterface $request): ?WorkFolderEntity
    {
        $body = $request->getParsedBody();
        $id = is_array($body) ? ($body[self::FIELD] ?? null) : (is_object($body) ? ($body->{self::FIELD} ?? null) : null);
        if ($id === null || $id === '') {
            return null;
        }
        if (!is_string($id) || !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $id)) {
            throw new ValidationException('Choose a project from the list.', self::FIELD);
        }

        try {
            $folder = $this->folders->ofId(new Id($id));
        } catch (WorkFolderNotFoundException $th) {
            throw new NotFoundException(param: self::FIELD, previous: $th);
        }

        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: self::FIELD);
        }

        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $folder);

        return $folder;
    }

    /**
     * The prompt with the project's style when « Avec le style du projet » is on (lot 8 of « Projets »): its colours and
     * tone, and its logo when the request carries it as a reference image. As typed otherwise.
     */
    public function styledPrompt(ServerRequestInterface $request, ?WorkFolderEntity $folder, string $prompt): string
    {
        $body = $request->getParsedBody();
        $body = is_object($body) ? (array) $body : (is_array($body) ? $body : []);
        if ($folder === null || !filter_var($body[self::STYLE_FIELD] ?? false, FILTER_VALIDATE_BOOL)) {
            return $prompt;
        }

        $kit = ($folder->getRootProject() ?? $folder)->getBrandKit();
        $logo = \WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::logoId($kit);
        $references = $body['source_image_ids'] ?? $body['source_image_ids[]'] ?? [];
        $style = \WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::forPicture($kit, $logo !== null && in_array($logo, (array) $references, true));
        if ($style === '') {
            return $prompt;
        }
        $prompt = trim($prompt);

        return $prompt === '' ? $style : rtrim($prompt, ". \n") . '. ' . $style;
    }

    /** A new creation goes in the project, as one made in the project's chat. */
    public function file(?WorkFolderEntity $folder, AbstractLibraryItemEntity $item, UserEntity $user): void
    {
        if ($folder === null) {
            return;
        }

        (new ChatCreationFiler($this->em, $this->events))->fileIn($folder, $item, $user);
        $this->em->flush();
    }

    /**
     * An item moved to another project (or out of any): its links in other folders go, with what they shared, and
     * the new project gets one, which reaches its Routines like any document added.
     */
    public function moved(AbstractLibraryItemEntity $item, ?WorkFolderEntity $to, UserEntity $user): void
    {
        $type = $item instanceof ConversationEntity ? WorkFolderLinkType::CONVERSATION : WorkFolderLinkType::LIBRARY_ITEM;
        $there = false;
        foreach ($this->links->filterFolderLevel()->filterByResource($type, $item->getId()) as $link) {
            if ($to !== null && $link->getFolder()->getId()->equals($to->getId())) {
                $there = true;
                continue;
            }
            $this->linkAccess?->remove($link);
            $this->links->remove($link);
        }

        if ($to !== null && !$there) {
            $link = new WorkFolderLinkEntity($to, $type, $item->getId(), $user);
            $link->setTitle($item->getTitle()->value ?: null);
            $this->links->add($link);
            $this->em->flush();
            $this->events?->folderLink($link);
        }

        $this->em->flush();
    }
}
