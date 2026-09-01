<?php

declare(strict_types=1);

namespace Publication\Domain\Repositories;

use Publication\Domain\Entities\PublicationSendEntity;
use Publication\Domain\Entities\PublicationSendRecipientEntity;
use Publication\Domain\ValueObjects\SendRecipientStatus;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface PublicationSendRecipientRepositoryInterface extends RepositoryInterface
{
    public function add(PublicationSendRecipientEntity $recipient): static;

    public function filterBySend(PublicationSendEntity|Id $send): static;

    public function filterByStatus(SendRecipientStatus $status): static;

    public function countBySendAndStatus(PublicationSendEntity|Id $send, SendRecipientStatus $status): int;
}
