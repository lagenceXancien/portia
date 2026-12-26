<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Access\Application\Services\AccessGrantManager;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\{AccessCapability, AccessRole};
use AgentWork\Domain\MissionException;
use Ai\Application\Services\Memory\MemoryWriteService;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Memory\MemoryText;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\{Content, ItemType, MemoryKind, SortParameter, Visibility};
use Presentation\Services\MemoryFeatureGate;
use Shared\Domain\ValueObjects\{Id, MaxResults, SortDirection};
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * What an Agent remembers from one work to the next (lot 4, 25/12): its own memory of a person, of the team, of a
 * project. Kept with the Chat's memories, so people read, correct and erase all of it in one screen.
 *
 * A person's memories are theirs alone: neither read nor written in a work someone else may write to. What the person
 * told the Chat is known to their Agents too; what an Agent remembers stays with that Agent.
 */
final class AgentRecall
{
    /** Marks a memory as an Agent's: the Chat leaves it out. */
    public const AGENT = 'memory_agent';
    public const SCOPE = 'memory_scope';
    public const PERSON = 'person';
    public const TEAM = 'team';
    public const PROJECT = 'project';

    /** ponytail: all of them are read at each work, so each memory is kept short; a search if that is ever too few. */
    private const LIMIT = 60;
    private const LONGEST = 600;

    private const SECRET = '/mot de passe|password|passphrase|api[ _-]?key|cl[ée] (?:api|secr[èe]te|priv[ée]e)'
        . '|num[ée]ro de carte|\bcv[vc]\b|\bcode pin\b|\b(?:sk|pk|ghp|xox[a-z])[-_][\w-]{12,}/iu';

    public function __construct(
        private LibraryItemRepositoryInterface $items,
        private MissionAccess $works,
        private AccessDecisionService $access,
        private AccessGrantManager $grants,
        private MemoryFeatureGate $gate,
        private MemoryWriteService $chat,
    ) {
    }

    /** Whether this work's Agent has a memory: a trial leaves no trace, and a plan may leave memory out. */
    public function isOn(array $mission): bool
    {
        return ($mission['payload']['created_by_trigger'] ?? '') !== 'agent_test'
            && !empty($mission['payload']['configuration']['agent_definition_id'])
            && $this->gate->isEnabledFor($this->works->identities($mission)[0]);
    }

    /**
     * What it knows at the start of this work. A person's part is absent, not empty, when others follow it.
     *
     * @return array<string,list<array{id:string,text:string,on:string}>> by scope
     */
    public function read(array $mission): array
    {
        if (!$this->isOn($mission)) {
            return [];
        }
        $known = $this->works->isFollowedByOthers($mission) ? [] : [self::PERSON => [
            ...$this->kept($mission, self::PERSON),
            ...$this->toldToTheChat($mission),
        ]];
        $known += [
            self::TEAM => $this->kept($mission, self::TEAM),
            self::PROJECT => $this->kept($mission, self::PROJECT),
        ];

        return array_map(static fn (array $memories): array => array_map(
            static fn (MemoryEntity $memory): array => [
                'id' => (string) $memory->getId(),
                'text' => (string) $memory->getContent()->value,
                'on' => ($memory->getUpdatedAt() ?? $memory->getCreatedAt())->format('d/m/Y'),
            ],
            $memories,
        ), $known);
    }

    /**
     * Remembers one thing, in place of others when it corrects them; without a text, only forgets those.
     *
     * @param list<string> $replaces
     * @return array<string,mixed> what the Agent is told
     */
    public function keep(array $mission, string $scope, string $text, array $replaces): array
    {
        if (!$this->isOn($mission)) {
            throw new MissionException('memory_off', 403, 'La mémoire est désactivée dans cet espace. Dis-le.');
        }
        if ($scope === self::PERSON && $this->works->isFollowedByOthers($mission)) {
            throw new MissionException('memory_of_a_person_in_shared_work', 403, 'D’autres personnes participent à ce '
                . 'travail : la mémoire d’une personne ne s’y lit pas et ne s’y écrit pas. Ce qui vaut pour tous se '
                . 'retient avec ' . MissionTools::REMEMBER_TEAM . '.');
        }
        $text = trim($text);
        if (mb_strlen($text) > self::LONGEST) {
            throw new MissionException('memory_too_long', 422, 'Un souvenir tient en une phrase ou deux : '
                . self::LONGEST . ' caractères au plus. Le reste a sa place dans un document.');
        }
        if (preg_match(self::SECRET, $text) === 1) {
            throw new MissionException('memory_secret_forbidden', 422, 'Un mot de passe, une clé ou un numéro de carte '
                . 'ne se retient jamais. Dis-le à la personne.');
        }
        [$workspace, $user] = $this->works->identities($mission);
        $folder = $scope === self::PROJECT ? $this->project($mission, $user) : null;

        $forgotten = $this->forget($mission, $user, $replaces);
        if ($text === '') {
            return ['forgotten' => $forgotten];
        }

        $kept = $this->kept($mission, $scope);
        foreach ($kept as $memory) {
            if ($memory->getMemoryHash() === (new MemoryText())->fingerprint($text)) {
                return ['remembered' => $text, 'id' => (string) $memory->getId(), 'forgotten' => $forgotten];
            }
        }
        if (count($kept) >= self::LIMIT) {
            throw new MissionException('memory_full', 422, 'Cette mémoire est pleine (' . self::LIMIT . ' souvenirs). '
                . 'Regroupe ou remplace les plus anciens avec replaces.');
        }

        $memory = new MemoryEntity($workspace, $user, new Content($text), kind: MemoryKind::FACT);
        $memory->addMeta(self::AGENT, $mission['payload']['configuration']['agent_definition_id']);
        $memory->addMeta('memory_agent_name', $mission['payload']['configuration']['agent_label'] ?? '');
        $memory->addMeta(self::SCOPE, $scope);
        $memory->addMeta('memory_from', $mission['payload']['conversation_id'] ?? null);
        $memory->setWorkFolder($folder);
        $this->items->add($memory);
        $this->items->flush();
        if ($scope === self::TEAM) {
            // Anyone in the team corrects or erases what is remembered for all of them.
            $this->grants->setWorkspaceGrant($user, $memory, AccessRole::EDITOR);
        }

        return ['remembered' => $text, 'id' => (string) $memory->getId(), 'forgotten' => $forgotten];
    }

    /** @return list<MemoryEntity> the latest first */
    private function kept(array $mission, string $scope): array
    {
        [$workspace, $user] = $this->works->identities($mission);
        $agent = (string) $mission['payload']['configuration']['agent_definition_id'];
        $items = $this->items->filterByWorkspace($workspace);
        if ($scope === self::PERSON) {
            $items = $items->filterByUser($user, Visibility::PRIVATE);
        }
        $items = $items->filterByType(ItemType::MEMORY)
            ->filterByMetaValue(self::AGENT, $agent)
            ->filterByMetaValue(self::SCOPE, $scope);
        if ($scope === self::PROJECT) {
            $folder = $this->folder($mission);
            if ($folder === null || !$this->access->isGranted(AccessCapability::READ, $user, $folder)) {
                return [];
            }
            $items = $items->filterByMetaValue('work_folder_id', (string) $folder->getId());
        }

        return $this->alive($items->sort(SortDirection::DESC, SortParameter::CREATED_AT)
            ->setMaxResults(new MaxResults(self::LIMIT)));
    }

    /** @return list<MemoryEntity> what the person told the Chat, those always kept in context first */
    private function toldToTheChat(array $mission): array
    {
        [$workspace, $user] = $this->works->identities($mission);
        $memories = $this->alive($this->items->filterByWorkspace($workspace)
            ->filterByUser($user, Visibility::PRIVATE)
            ->filterByType(ItemType::MEMORY)
            ->excludeMetaKey(self::AGENT)
            ->sort(SortDirection::DESC, SortParameter::CREATED_AT)
            ->setMaxResults(new MaxResults(250)));
        $rank = static fn (MemoryEntity $memory): int => match (true) {
            $memory->isPinned() => 0,
            $memory->getKind() === MemoryKind::PREFERENCE => 1,
            default => 2,
        };
        usort($memories, static fn (MemoryEntity $one, MemoryEntity $two): int => $rank($one) <=> $rank($two));

        return array_slice($memories, 0, 20);
    }

    /** @return list<MemoryEntity> */
    private function alive(iterable $items): array
    {
        $memories = [];
        foreach ($items as $item) {
            if ($item instanceof MemoryEntity && !$item->isExpired() && !$item->isTrashed()) {
                $memories[] = $item;
            }
        }

        return $memories;
    }

    /**
     * @param list<string> $ids
     * @return int how many were erased; one it may not touch is as if it did not exist
     */
    private function forget(array $mission, UserEntity $user, array $ids): int
    {
        $agent = (string) $mission['payload']['configuration']['agent_definition_id'];
        $isShared = $this->works->isFollowedByOthers($mission);
        $erased = 0;
        foreach (array_unique($ids) as $id) {
            try {
                $memory = $this->items->ofId(new Id($id));
            } catch (\Throwable) {
                continue;
            }
            $from = $memory->getMeta(self::AGENT);
            $isPersonal = !in_array($memory->getMeta(self::SCOPE), [self::TEAM, self::PROJECT], true);
            if (
                !$memory instanceof MemoryEntity || ($from !== null && $from !== $agent) || ($isPersonal && $isShared)
                || (string) $memory->getWorkspace()->getId() !== $mission['workspace_id']
                || !$this->access->isGranted(AccessCapability::EDIT, $user, $memory)
            ) {
                continue;
            }
            if ($from === null) {
                // The Chat also finds its own by meaning: what it searches goes with it.
                $this->chat->forget($user, $memory->getWorkspace(), $memory->getId());
            } else {
                $this->items->remove($memory);
            }
            $erased++;
        }
        $this->items->flush();

        return $erased;
    }

    private function project(array $mission, UserEntity $user): WorkFolderEntity
    {
        $folder = $this->folder($mission);
        if ($folder === null) {
            throw new MissionException('memory_project_missing', 422, 'Ce travail n’est pas dans un projet.');
        }
        if (!$this->access->isGranted(AccessCapability::CREATE_CHILD, $user, $folder)) {
            throw new MissionException('memory_project_read_only', 403, 'La personne ne peut que lire ce projet.');
        }

        return $folder;
    }

    private function folder(array $mission): ?WorkFolderEntity
    {
        [$workspace, $user] = $this->works->identities($mission);
        foreach ($mission['payload']['sources'] ?? [] as $source) {
            if (($source['type'] ?? '') === 'work_folder') {
                $folder = $this->works->sources([$source], $workspace, $user)[0];

                return $folder instanceof WorkFolderEntity ? $folder : null;
            }
        }

        return null;
    }
}
