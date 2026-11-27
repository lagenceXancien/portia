<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Entities;

use Ai\Domain\Entities\DocumentEntity;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

/**
 * @SuppressWarnings(PHPMD.TooManyFields) a task's columns, one more with its assignee (trou n°8)
 */
#[ORM\Entity]
#[ORM\Table(name: 'work_folder_task')]
#[ORM\Index(columns: ['folder_id', 'status'], name: 'IDX_WORK_FOLDER_TASK_FOLDER_STATUS')]
#[ORM\Index(columns: ['folder_id', 'due_at'], name: 'IDX_WORK_FOLDER_TASK_FOLDER_DUE')]
#[ORM\Index(columns: ['folder_id', 'sort_order'], name: 'IDX_WORK_FOLDER_TASK_FOLDER_SORT')]
#[ORM\Index(columns: ['folder_id'], name: 'IDX_WORK_FOLDER_TASK_FOLDER')]
#[ORM\Index(columns: ['document_id'], name: 'IDX_WORK_FOLDER_TASK_DOCUMENT')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_WORK_FOLDER_TASK_USER')]
#[ORM\Index(columns: ['assignee_id', 'status'], name: 'IDX_WORK_FOLDER_TASK_ASSIGNEE')]
#[ORM\HasLifecycleCallbacks]
class WorkFolderTaskEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::TEXT, name: 'description', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkFolderTaskStatus::class, name: 'status')]
    private WorkFolderTaskStatus $status;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkFolderTaskPriority::class, name: 'priority')]
    private WorkFolderTaskPriority $priority;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'due_at', nullable: true)]
    private ?DateTimeInterface $dueAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'remind_at', nullable: true)]
    private ?DateTimeInterface $remindAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'completed_at', nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    #[ORM\Column(type: Types::INTEGER, name: 'sort_order', options: ['default' => 0])]
    private int $sortOrder = 0;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class, inversedBy: 'tasks')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    #[ORM\ManyToOne(targetEntity: DocumentEntity::class)]
    #[ORM\JoinColumn(name: 'document_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private DocumentEntity $document;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $user = null;

    /** Who must do the task (trou n°8); the creator until someone else is chosen. */
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'assignee_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $assignee = null;

    /**
     * The others who have the task with its assignee (Yves 24/11). One status for all: finished by one, finished for
     * all. The assignee stays the first person, for counts, reminders and the processes.
     *
     * @var Collection<int,UserEntity>
     */
    #[ORM\ManyToMany(targetEntity: UserEntity::class)]
    #[ORM\JoinTable(name: 'work_folder_task_assignee')]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'user_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Collection $coAssignees;

    /** When the assignee was last reminded; cleared when the due date, reminder or assignee changes. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'reminder_sent_at', nullable: true)]
    private ?DateTimeInterface $reminderSentAt = null;

    public function __construct(
        WorkFolderEntity $folder,
        string $title,
        DocumentEntity $document,
        ?UserEntity $user = null
    ) {
        $this->id = new Id();
        $this->folder = $folder;
        $this->title = trim($title);
        $this->document = $document;
        $this->user = $user;
        $this->assignee = $user;
        $this->coAssignees = new ArrayCollection();
        $this->status = WorkFolderTaskStatus::TODO;
        $this->priority = WorkFolderTaskPriority::NORMAL;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getFolder(): WorkFolderEntity
    {
        return $this->folder;
    }

    public function getDocument(): DocumentEntity
    {
        return $this->document;
    }

    public function setDocument(DocumentEntity $document): self
    {
        $this->document = $document;
        return $this;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getAssignee(): ?UserEntity
    {
        return $this->assignee;
    }

    public function setAssignee(?UserEntity $assignee): self
    {
        if ($assignee?->getId()->getValue()->toString() !== $this->assignee?->getId()->getValue()->toString()) {
            $this->reminderSentAt = null;
        }
        $this->assignee = $assignee;
        return $this;
    }

    /** @return list<UserEntity> the assignee first, then the others; nobody when the task has no assignee. */
    public function getAssignees(): array
    {
        $people = $this->assignee ? [$this->assignee] : [];
        foreach ($this->coAssignees ?? [] as $person) {
            if (!$this->isAssignee($person, $people)) {
                $people[] = $person;
            }
        }

        return $people;
    }

    /**
     * Who has the task: the first becomes the assignee, the others share it.
     *
     * @param list<UserEntity> $people
     */
    public function setAssignees(array $people): self
    {
        $unique = [];
        foreach ($people as $person) {
            if (!$this->isAssignee($person, $unique)) {
                $unique[] = $person;
            }
        }
        $this->setAssignee($unique[0] ?? null);
        $this->coAssignees ??= new ArrayCollection();
        $this->coAssignees->clear();
        foreach (array_slice($unique, 1) as $person) {
            $this->coAssignees->add($person);
        }

        return $this;
    }

    /** @param null|list<UserEntity> $among the task's people when null */
    public function isAssignee(?UserEntity $person, ?array $among = null): bool
    {
        if ($person === null) {
            return false;
        }
        $id = $person->getId()->getValue()->toString();
        foreach ($among ?? $this->getAssignees() as $one) {
            if ($one->getId()->getValue()->toString() === $id) {
                return true;
            }
        }

        return false;
    }

    public function getReminderSentAt(): ?DateTimeInterface
    {
        return $this->reminderSentAt;
    }

    public function markReminderSent(DateTimeInterface $sentAt): self
    {
        $this->reminderSentAt = $sentAt;
        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = trim($title);
        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description ? trim($description) : null;
        return $this;
    }

    public function getStatus(): WorkFolderTaskStatus
    {
        return $this->status;
    }

    public function setStatus(WorkFolderTaskStatus $status): self
    {
        $this->status = $status;
        $this->completedAt = $status === WorkFolderTaskStatus::DONE
            ? ($this->completedAt ?? new DateTime())
            : null;

        return $this;
    }

    public function getPriority(): WorkFolderTaskPriority
    {
        return $this->priority;
    }

    public function setPriority(WorkFolderTaskPriority $priority): self
    {
        $this->priority = $priority;
        return $this;
    }

    public function getDueAt(): ?DateTimeInterface
    {
        return $this->dueAt;
    }

    public function setDueAt(?DateTimeInterface $dueAt): self
    {
        if ($dueAt?->getTimestamp() !== $this->dueAt?->getTimestamp()) {
            $this->reminderSentAt = null;
        }
        $this->dueAt = $dueAt;
        return $this;
    }

    public function getRemindAt(): ?DateTimeInterface
    {
        return $this->remindAt;
    }

    public function setRemindAt(?DateTimeInterface $remindAt): self
    {
        if ($remindAt?->getTimestamp() !== $this->remindAt?->getTimestamp()) {
            $this->reminderSentAt = null;
        }
        $this->remindAt = $remindAt;
        return $this;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): self
    {
        $this->sortOrder = $sortOrder;
        return $this;
    }

    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    public function setMetadata(?array $metadata): self
    {
        $this->metadata = $metadata;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
