<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[ORM\Entity]
#[ORM\Table(name: 'client_presentation_comment')]
#[ORM\Index(columns: ['presentation_id', 'status', 'created_at'], name: 'IDX_CLIENT_PRESENTATION_COMMENT_STATUS')]
#[ORM\HasLifecycleCallbacks]
class ClientPresentationCommentEntity
{
    public const STATUS_OPEN = 'open';
    public const STATUS_RESOLVED = 'resolved';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: ClientPresentationEntity::class)]
    #[ORM\JoinColumn(name: 'presentation_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ClientPresentationEntity $presentation;

    #[ORM\ManyToOne(targetEntity: ClientPresentationRecipientEntity::class)]
    #[ORM\JoinColumn(name: 'recipient_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?ClientPresentationRecipientEntity $recipient = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'author_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $authorUser = null;

    #[ORM\Column(type: Types::STRING, length: 128, name: 'block_id', nullable: true)]
    private ?string $blockId = null;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'asset_type', nullable: true)]
    private ?string $assetType = null;

    #[ORM\Column(type: Types::STRING, length: 128, name: 'asset_id', nullable: true)]
    private ?string $assetId = null;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'author_name')]
    private string $authorName;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'author_email')]
    private string $authorEmail;

    #[ORM\Column(type: Types::TEXT, name: 'message')]
    private string $message;

    /**
     * The points a client placed on the render (e26): x and y from 0 to 1 over the picture, t the second
     * of a video, and the remark. Null for a plain comment.
     *
     * @var null|list<array{x: float, y: float, t: ?float, text: string}>
     */
    #[ORM\Column(type: Types::JSON, name: 'annotations', nullable: true)]
    private ?array $annotations = null;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'status')]
    private string $status = self::STATUS_OPEN;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'resolved_at', nullable: true)]
    private ?DateTimeInterface $resolvedAt = null;

    public function __construct(
        ClientPresentationEntity $presentation,
        string $authorName,
        string $authorEmail,
        string $message,
        ?ClientPresentationRecipientEntity $recipient = null,
        ?string $blockId = null,
        ?string $assetType = null,
        ?string $assetId = null,
        ?UserEntity $authorUser = null,
    ) {
        $this->id = new Id();
        $this->presentation = $presentation;
        $this->recipient = $recipient;
        $this->authorUser = $authorUser;
        $this->authorName = trim($authorName);
        $this->authorEmail = trim($authorEmail);
        $this->message = trim($message);
        $this->blockId = $this->cleanNullable($blockId);
        $this->assetType = $this->cleanNullable($assetType);
        $this->assetId = $this->cleanNullable($assetId);
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = new DateTime();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getPresentation(): ClientPresentationEntity
    {
        return $this->presentation;
    }

    public function getRecipient(): ?ClientPresentationRecipientEntity
    {
        return $this->recipient;
    }

    public function getBlockId(): ?string
    {
        return $this->blockId;
    }

    public function getAssetType(): ?string
    {
        return $this->assetType;
    }

    public function getAssetId(): ?string
    {
        return $this->assetId;
    }

    public function getAuthorName(): string
    {
        return $this->authorName;
    }

    public function getAuthorEmail(): string
    {
        return $this->authorEmail;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function setMessage(string $message): self
    {
        $message = trim($message);
        if ($message === '') {
            throw new \DomainException('A comment cannot be empty.');
        }
        $this->message = $message;
        return $this;
    }

    /** @return null|list<array{x: float, y: float, t: ?float, text: string}> */
    public function getAnnotations(): ?array
    {
        return $this->annotations;
    }

    /**
     * At most 8 points, kept inside the picture, each with a remark (e26).
     *
     * @return null|list<array{x: float, y: float, t: ?float, text: string}>
     */
    public static function cleanAnnotations(mixed $points): ?array
    {
        if (!is_array($points)) {
            return null;
        }

        $clean = [];
        foreach (array_slice(array_values($points), 0, 8) as $point) {
            $point = (array) $point;
            $text = trim(mb_substr((string) ($point['text'] ?? ''), 0, 500));
            if ($text === '' || !is_numeric($point['x'] ?? null) || !is_numeric($point['y'] ?? null)) {
                continue;
            }
            $clean[] = [
                'x' => round(max(0.0, min(1.0, (float) $point['x'])), 4),
                'y' => round(max(0.0, min(1.0, (float) $point['y'])), 4),
                't' => is_numeric($point['t'] ?? null) ? round(max(0.0, (float) $point['t']), 2) : null,
                'text' => $text,
            ];
        }

        return $clean === [] ? null : $clean;
    }

    public function setAnnotations(?array $annotations): self
    {
        $this->annotations = self::cleanAnnotations($annotations);
        return $this;
    }

    public function getAuthorUser(): ?UserEntity
    {
        return $this->authorUser;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function resolve(): self
    {
        $this->status = self::STATUS_RESOLVED;
        $this->resolvedAt = new DateTimeImmutable();
        return $this;
    }

    public function reopen(): self
    {
        $this->status = self::STATUS_OPEN;
        $this->resolvedAt = null;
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

    public function getResolvedAt(): ?DateTimeInterface
    {
        return $this->resolvedAt;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }

    private function cleanNullable(?string $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
}
