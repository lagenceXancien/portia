<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use Ai\Application\Services\Context\CompactionSnapshot;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\MessageNotFoundException;
use Ai\Domain\ValueObjects\State;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Exception;
use Override;
use Shared\Domain\ValueObjects\Id;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
class ConversationEntity extends AbstractLibraryItemEntity implements
    VectorSearchContextInterface
{
    /** @var Collection<int,MessageEntity> */
    #[ORM\OneToMany(targetEntity: MessageEntity::class, mappedBy: 'conversation', cascade: ['persist', 'remove'])]
    private Collection $messages;

    /** @var Collection<int,ConversationCompactionEntity> */
    #[ORM\OneToMany(targetEntity: ConversationCompactionEntity::class, mappedBy: 'conversation', cascade: ['persist', 'remove'])]
    private Collection $compactions;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user
    ) {
        parent::__construct(
            $workspace,
            $user,
            new Model(),
        );

        $this->messages = new ArrayCollection();
        $this->compactions = new ArrayCollection();
        $this->state = State::COMPLETED;
    }

    public function addCompaction(ConversationCompactionEntity $compaction): self
    {
        if (!isset($this->compactions)) {
            $this->compactions = new ArrayCollection();
        }

        if (!$this->compactions->contains($compaction)) {
            $this->compactions->add($compaction);
        }

        return $this;
    }

    /**
     * @return list<ConversationCompactionEntity>
     */
    public function getCompactions(): array
    {
        if (!isset($this->compactions)) {
            return [];
        }

        $items = array_values($this->compactions->toArray());
        usort(
            $items,
            static fn(ConversationCompactionEntity $a, ConversationCompactionEntity $b): int =>
                $a->getCreatedAt()->getTimestamp() <=> $b->getCreatedAt()->getTimestamp()
        );

        return $items;
    }

    /**
     * @return array<string, CompactionSnapshot>
     */
    public function getCompactionSnapshots(): array
    {
        $snapshots = [];
        foreach ($this->getCompactions() as $compaction) {
            $snapshot = $compaction->toSnapshot();
            $snapshots[$snapshot->upToMessageId] = $snapshot;
        }

        return $snapshots;
    }

    public function addMessage(MessageEntity $message): self
    {
        $this->messages->add($message);

        $this->cost = new CreditCount(
            (float) $this->cost->value + (float) $message->getCost()->value
        );

        return $this;
    }

    /**
     * @return Traversable<MessageEntity>
     * @throws Exception
     */
    public function getMessages(
        int $start = 0,
        ?int $limit = null
    ): Traversable {
        yield from $this->messages->slice($start, $limit);
    }

    public function findMessage(Id|MessageEntity $id): MessageEntity
    {
        if ($id instanceof MessageEntity) {
            $id = $id->getId();
        }

        /** @var MessageEntity */
        foreach ($this->messages as $message) {
            if ($message->getId()->equals($id)) {
                return $message;
            }
        }

        throw new MessageNotFoundException($id);
    }

    public function getLastMessage(): ?MessageEntity
    {
        return  $this->messages->last() ?: null;
    }

    #[Override]
    public function getFiles(): Traversable
    {
        yield from parent::getFiles();

        foreach ($this->messages as $message) {
            yield from $message->getFiles();
        }
    }

    #[Override]
    public function getSearchNamespace(): string
    {
        return 'conversation_' . $this->getId();
    }

    #[Override]
    public function getDatasetIds(): iterable
    {
        foreach ($this->getFiles() as $file) {
            yield $file->getId();
        }
    }
}
