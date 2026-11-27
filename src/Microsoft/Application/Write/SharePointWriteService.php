<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use Dataset\Domain\Entities\FileUnitEntity;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use File\Domain\Entities\AbstractFileEntity;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\GraphUnknownOutcomeException;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\ValueObjects\SharePointWriteTarget;
use Microsoft\Domain\Entities\SharePointWriteConfirmationEntity;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Microsoft\Domain\Repositories\SharePointWriteConfirmationRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointWriteAction;
use Microsoft\Domain\ValueObjects\SharePointWriteConflict;
use Microsoft\Domain\ValueObjects\SharePointWriteState;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

final class SharePointWriteService
{
    public function __construct(
        private SharePointWritePolicy $policy,
        private SharePointWriteAdapterInterface $adapter,
        private SharePointWriteConfirmationRepositoryInterface $confirmations,
        private SharePointWriteOperationRepositoryInterface $operations,
        private PrivateStorageInterface $privateStorage,
        private CdnInterface $cdn,
        private WorkFolderLinkRepositoryInterface $links,
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
        private int $maxActiveWorkspace = 3,
        private int $maxActiveTenant = 12,
    ) {
    }

    public function previewFolder(
        UserEntity $actor,
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
        string $parentItemId,
        string $name,
    ): SharePointWritePreview {
        return $this->preview($actor, SharePointWriteTarget::ofBinding($binding), $context, SharePointWriteAction::CREATE_FOLDER, $parentItemId, $name, null, 0);
    }

    public function previewUpload(
        UserEntity $actor,
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
        FileUnitEntity $source,
        string $parentItemId,
        string $name,
        string $mime,
    ): SharePointWritePreview {
        $this->assertSource($binding, $source);
        $size = $source->getFile()->getSize()->value;
        if ($size < 1 || $size > 1073741824 || !$this->allowedMime($name, $mime)) {
            throw new DomainException('SharePoint upload source is outside policy.');
        }
        $hash = $this->hashSource($source);
        return $this->preview(
            $actor,
            SharePointWriteTarget::ofBinding($binding),
            $context,
            SharePointWriteAction::UPLOAD_FILE,
            $parentItemId,
            $name,
            $source,
            $size,
            $mime,
            $hash,
        );
    }

    public function createFolder(
        UserEntity $actor,
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
        string $confirmationToken,
        string $parentItemId,
        string $name,
        string $idempotencyKey,
    ): SharePointWriteOperationEntity {
        return $this->execute(
            $actor,
            SharePointWriteTarget::ofBinding($binding),
            $context,
            SharePointWriteAction::CREATE_FOLDER,
            $confirmationToken,
            $parentItemId,
            $name,
            $idempotencyKey,
        );
    }

    public function upload(
        UserEntity $actor,
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
        FileUnitEntity $source,
        string $confirmationToken,
        string $parentItemId,
        string $name,
        string $mime,
        string $idempotencyKey,
    ): SharePointWriteOperationEntity {
        $this->assertSource($binding, $source);
        $path = $source->getFile()->getObjectKey()->value;
        $storage = $source->getFile()->getStorage()->value === PrivateStorageInterface::LOOKUP_KEY
            ? $this->privateStorage : $this->cdn;
        $stream = $storage->readStream($path);
        if (!is_resource($stream)) {
            throw new DomainException('SharePoint upload source is unavailable.');
        }
        try {
            $hashContext = hash_init('sha256');
            hash_update_stream($hashContext, $stream);
            $sourceHash = hash_final($hashContext);
            rewind($stream);
            return $this->execute(
                $actor,
                SharePointWriteTarget::ofBinding($binding),
                $context,
                SharePointWriteAction::UPLOAD_FILE,
                $confirmationToken,
                $parentItemId,
                $name,
                $idempotencyKey,
                $source,
                $sourceHash,
                $mime,
                $stream,
            );
        } finally {
            fclose($stream);
        }
    }

    /**
     * « Ranger dans SharePoint »: the bytes go to a folder of the target, as
     * the person, and a file of the same name becomes a new version. The
     * screen confirmed; no token is needed.
     */
    public function file(
        UserEntity $actor,
        SharePointWriteTarget $target,
        GraphSecurityContext $context,
        SharePointFileSource $source,
        string $idempotencyKey,
        ?string $folderItemId = null,
    ): SharePointWriteOperationEntity {
        if ($source->size < 1 || $source->size > 1073741824 || !$this->allowedMime($source->name, $source->mime)) {
            throw new DomainException('SharePoint upload source is outside policy.');
        }

        return $this->execute(
            $actor,
            $target,
            $context,
            SharePointWriteAction::UPLOAD_FILE,
            null,
            $folderItemId ?? $target->rootItemId,
            $source->name,
            $idempotencyKey,
            null,
            $source->hash,
            $source->mime,
            $source->stream,
            SharePointWriteConflict::REPLACE,
            $source->size,
        );
    }

    public function cancel(UserEntity $actor, SharePointWriteOperationEntity $operation): void
    {
        $operation->cancel();
        $this->adapter->cancel($operation);
        $this->em->flush();
        $this->record('microsoft.sharepoint.write_cancelled', $actor, $operation);
    }

    private function preview(
        UserEntity $actor,
        SharePointWriteTarget $target,
        GraphSecurityContext $context,
        SharePointWriteAction $action,
        string $parentItemId,
        string $name,
        ?FileUnitEntity $source,
        int $size,
        ?string $mime = null,
        ?string $sourceHash = null,
    ): SharePointWritePreview {
        $binding = $target->binding ?? throw new DomainException('A confirmed SharePoint write needs a binding.');
        $this->policy->assertWritable($context, $target, $parentItemId, $name);
        $payloadHash = $this->payloadHash($target, $action, $parentItemId, $name, $source, $mime, $sourceHash);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = (new DateTimeImmutable())->add(new DateInterval('PT5M'));
        $confirmation = new SharePointWriteConfirmationEntity(
            $binding,
            $actor,
            $action,
            $payloadHash,
            hash('sha256', $token),
            $expiresAt,
        );
        $this->confirmations->add($confirmation);
        $this->em->flush();
        $this->record('microsoft.sharepoint.write_previewed', $actor, null, $binding, $action);
        return new SharePointWritePreview($token, $expiresAt, $action->value, $binding->getDisplayPath(), $name, $size);
    }

    /**
     * @param string|null $confirmationToken null when the screen itself confirmed (« Ranger dans SharePoint »)
     * @param resource|null $stream
     * @SuppressWarnings(PHPMD.ExcessiveParameterList) one path for the confirmed and the direct writes
     */
    private function execute(
        UserEntity $actor,
        SharePointWriteTarget $target,
        GraphSecurityContext $context,
        SharePointWriteAction $action,
        ?string $confirmationToken,
        string $parentItemId,
        string $name,
        string $idempotencyKey,
        ?FileUnitEntity $source = null,
        ?string $sourceHash = null,
        ?string $mime = null,
        mixed $stream = null,
        SharePointWriteConflict $onConflict = SharePointWriteConflict::FAIL,
        ?int $size = null,
    ): SharePointWriteOperationEntity {
        $existing = $this->operations->findForWorkspaceAndIdempotency($context->workspaceId, $idempotencyKey);
        if ($existing !== null) {
            if (!$existing->matches($target, $action, $parentItemId, $name, $sourceHash)) {
                throw new DomainException('Idempotency key is already bound to another SharePoint write.');
            }
            if ($action === SharePointWriteAction::UPLOAD_FILE && $existing->getState() === SharePointWriteState::RUNNING) {
                try {
                    $this->policy->assertWritable($context, $target, $parentItemId, $name);
                    $result = $this->adapter->upload(
                        $context,
                        $existing,
                        $stream,
                        fn() => $this->policy->assertWritable($context, $target, $parentItemId, $name),
                        $onConflict,
                    );
                    $existing->succeed(['id' => $result->id, 'etag' => $result->etag, 'web_url' => $result->webUrl]);
                    $this->record('microsoft.sharepoint.write_resumed', $actor, $existing);
                } catch (GraphUnknownOutcomeException) {
                    $existing->unknown();
                    $this->record('microsoft.sharepoint.write_unknown', $actor, $existing);
                } catch (GraphClientException $error) {
                    $error->publicCode === 'GRAPH_CONFLICT' ? $existing->conflict() : $existing->fail($error->publicCode);
                    $this->record('microsoft.sharepoint.write_failed', $actor, $existing);
                } catch (Throwable $error) {
                    $existing->fail();
                    $this->record('microsoft.sharepoint.write_failed', $actor, $existing);
                    throw $error;
                } finally {
                    $this->em->flush();
                }
            }
            return $existing;
        }
        $this->assertCapacity($target);
        $this->policy->assertWritable($context, $target, $parentItemId, $name);
        $payloadHash = $this->payloadHash(
            $target,
            $action,
            $parentItemId,
            $name,
            $source,
            $mime,
            $sourceHash,
        );
        $operation = new SharePointWriteOperationEntity(
            $target,
            $actor,
            $action,
            $parentItemId,
            $name,
            $idempotencyKey,
            $source,
            $sourceHash,
            $mime,
            $size ?? $source?->getFile()->getSize()->value ?? 0,
        );
        $this->em->wrapInTransaction(function () use ($confirmationToken, $context, $actor, $action, $payloadHash, $operation): void {
            if ($confirmationToken !== null) {
                $confirmation = $this->confirmations->lockForWorkspaceAndTokenHash(
                    $context->workspaceId,
                    hash('sha256', $confirmationToken),
                );
                if ($confirmation === null) {
                    throw new DomainException('SharePoint write confirmation is invalid or expired.');
                }
                $confirmation->consume($actor, $action, $payloadHash);
            }
            $operation->authorize();
            $this->operations->add($operation);
            $this->em->flush();
        });
        $operation->start();
        $this->em->flush();
        try {
            $result = $action === SharePointWriteAction::CREATE_FOLDER
                ? $this->adapter->createFolder(
                    $context,
                    $target->binding ?? throw new DomainException('Folders are only made inside a binding.'),
                    $parentItemId,
                    $name,
                    $idempotencyKey,
                )
                : $this->adapter->upload(
                    $context,
                    $operation,
                    $stream,
                    fn() => $this->policy->assertWritable($context, $target, $parentItemId, $name),
                    $onConflict,
                );
            $operation->succeed(['id' => $result->id, 'etag' => $result->etag, 'web_url' => $result->webUrl]);
            $this->record('microsoft.sharepoint.write_succeeded', $actor, $operation);
        } catch (GraphUnknownOutcomeException $error) {
            $operation->unknown();
            $this->record('microsoft.sharepoint.write_unknown', $actor, $operation);
        } catch (GraphClientException $error) {
            $error->publicCode === 'GRAPH_CONFLICT' ? $operation->conflict() : $operation->fail($error->publicCode);
            $this->record('microsoft.sharepoint.write_failed', $actor, $operation);
        } catch (Throwable $error) {
            $operation->fail();
            $this->record('microsoft.sharepoint.write_failed', $actor, $operation);
            throw $error;
        } finally {
            $this->em->flush();
        }
        return $operation;
    }

    private function assertSource(SharePointBindingEntity $binding, FileUnitEntity $source): void
    {
        $linked = $this->links
            ->filterByFolder($binding->getWorkFolder())
            ->filterByType(WorkFolderLinkType::FILE)
            ->filterByResource(WorkFolderLinkType::FILE, $source->getId())
            ->count() > 0;
        if (!$source->getWorkspace()?->getId()->equals($binding->getWorkspace()->getId()) || !$linked) {
            throw new DomainException('SharePoint upload source is unavailable.');
        }
    }
    private function allowedMime(string $name, string $mime): bool
    {
        $allowed = [
            'pdf' => ['application/pdf'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'txt' => ['text/plain'],
            'md' => ['text/markdown', 'text/plain'],
            'csv' => ['text/csv', 'text/plain'],
            'json' => ['application/json', 'text/plain'],
            'png' => ['image/png'],
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            // What the Studios make (lot 6): images, films, voices and music.
            'webp' => ['image/webp'],
            'gif' => ['image/gif'],
            'mp4' => ['video/mp4'],
            'webm' => ['video/webm'],
            'mov' => ['video/quicktime'],
            'mp3' => ['audio/mpeg'],
            'wav' => ['audio/wav', 'audio/x-wav'],
            'm4a' => ['audio/mp4', 'audio/x-m4a'],
            'ogg' => ['audio/ogg'],
        ];
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return isset($allowed[$extension]) && in_array(strtolower(trim($mime)), $allowed[$extension], true);
    }
    private function assertCapacity(SharePointWriteTarget $target): void
    {
        if (
            $this->operations->countActiveForWorkspace($target->workspace->getId()) >= $this->maxActiveWorkspace
            || $this->operations->countActiveForTenant($target->site()->getConnection()->getTenantId()->value) >= $this->maxActiveTenant
        ) {
            throw new DomainException('SharePoint write capacity is temporarily exhausted.');
        }
    }
    private function hashSource(FileUnitEntity $source): string
    {
        $storage = $source->getFile()->getStorage()->value === PrivateStorageInterface::LOOKUP_KEY
            ? $this->privateStorage : $this->cdn;
        $stream = $storage->readStream($source->getFile()->getObjectKey()->value);
        if (!is_resource($stream)) {
            throw new DomainException('SharePoint upload source is unavailable.');
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
    private function payloadHash(SharePointWriteTarget $target, SharePointWriteAction $action, string $parentItemId, string $name, ?FileUnitEntity $source, ?string $mime, ?string $sourceHash): string
    {
        return hash('sha256', implode('|', [(string) $target->workspace->getId(), $target->key(), $action->value, $parentItemId, $name, $source === null ? '' : (string) $source->getId(), $mime ?? '', $sourceHash ?? '']));
    }
    private function record(string $event, UserEntity $actor, ?SharePointWriteOperationEntity $operation = null, ?SharePointBindingEntity $binding = null, ?SharePointWriteAction $action = null): void
    {
        $binding ??= $operation?->getBinding();
        $workspace = $operation?->getWorkspace() ?? $binding?->getWorkspace();
        if ($workspace === null) {
            return;
        }
        $subject = $operation === null ? (string) $binding?->getId() : (string) $operation->getId();
        $this->audit?->recordBestEffort($event, 'success', 'user', (string) $actor->getId(), 'sharepoint_write', substr(hash('sha256', $subject), 0, 16), (string) $workspace->getId(), ['action' => ($action ?? $operation?->getAction())?->value, 'state' => $operation?->getState()->value]);
    }
}
