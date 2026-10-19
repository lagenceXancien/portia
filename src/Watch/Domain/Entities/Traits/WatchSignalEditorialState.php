<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Watch\Domain\ValueObjects\WatchSignalDisposition;

trait WatchSignalEditorialState
{
    /**
     * @var null|array{headline:string,summary:string,analysis:string,takeaways:list<string>,so_what:string}
     */
    #[ORM\Column(type: Types::JSON, name: 'article', nullable: true)]
    private ?array $article = null;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchSignalDisposition::class)]
    private WatchSignalDisposition $disposition;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'reviewed_at', nullable: true)]
    private ?DateTimeInterface $reviewedAt = null;

    #[ORM\Column(type: Types::TEXT, name: 'review_note', nullable: true)]
    private ?string $reviewNote = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    protected function initializeSignalEditorialState(
        WatchSignalDisposition $disposition,
        DateTimeImmutable $createdAt,
    ): void {
        $this->disposition = $disposition;
        $this->createdAt = $createdAt;
    }

    /**
     * @return null|array{
     *     headline:string,summary:string,analysis:string,takeaways:list<string>,so_what:string
     * }
     */
    public function getArticle(): ?array
    {
        return $this->article;
    }

    /**
     * @param array{
     *     headline:string,summary:string,analysis:string,takeaways:list<string>,so_what:string
     * } $article
     */
    public function publishArticle(array $article): self
    {
        $this->article = $article;
        return $this;
    }

    public function getDisposition(): WatchSignalDisposition
    {
        return $this->disposition;
    }

    public function getReviewedAt(): ?DateTimeInterface
    {
        return $this->reviewedAt;
    }

    public function getReviewNote(): ?string
    {
        return $this->reviewNote;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function review(WatchSignalDisposition $disposition, ?string $note = null): self
    {
        $this->disposition = $disposition;
        $this->reviewedAt = new DateTimeImmutable();
        $this->reviewNote = $note === null ? null : mb_substr(trim($note), 0, 2000);
        return $this;
    }
}
