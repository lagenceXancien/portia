<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\{Model, Title};
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\{ObjectKey, Size, Storage, Url};
use Psr\Http\Message\UploadedFileInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Reuses private storage and library documents; uploading never reserves credits. */
final class MissionUploads
{
    /** What an Agent opens; svg and fonts (t13) are a client's logo and typefaces, for the video Agent's end card. */
    public const FORMATS = [
        'pdf', 'txt', 'md', 'csv', 'json', 'xml', 'docx', 'xlsx', 'pptx', 'odt', 'ods',
        'png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', ...MissionMedia::FONT_EXTENSIONS,
    ];

    public function __construct(private MissionStore $store, private MissionAccess $access, private EntityManagerInterface $em, private PrivateStorageInterface $storage) {}
    public function upload(WorkspaceEntity $workspace, UserEntity $user, UploadedFileInterface $upload, string $key): array
    {
        $this->access->member($workspace, $user);
        if ($upload->getError() !== UPLOAD_ERR_OK || $upload->getSize() === null || $upload->getSize() < 1 || $upload->getSize() > 50 * 1024 * 1024) { throw new MissionException('mission_upload_size_invalid', 422); }
        $name = mb_substr(preg_replace('/[^\pL\pN._-]+/u', '-', basename(str_replace('\\', '/', $upload->getClientFilename() ?? 'document'))) ?: 'document', 0, 120);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($extension, self::FORMATS, true)) {
            throw new MissionException('mission_upload_format_unsupported', 422);
        }
        $input = $upload->getStream(); $input->rewind(); $stream = tmpfile();
        if ($stream === false) { throw new MissionException('mission_upload_unavailable'); }
        try {
            $size = 0; $hash = hash_init('sha256');
            while (!$input->eof()) {
                $chunk = $input->read(65536); $size += strlen($chunk);
                if ($size > 50 * 1024 * 1024) { throw new MissionException('mission_upload_size_invalid', 422); }
                hash_update($hash, $chunk);
                if (fwrite($stream, $chunk) !== strlen($chunk)) { throw new MissionException('mission_upload_unavailable'); }
            }
            if ($size !== $upload->getSize()) { throw new MissionException('mission_upload_size_invalid', 422); }
            $sha = hash_final($hash); rewind($stream);
            $sample = fread($stream, 65536); rewind($stream);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($sample);
            if (in_array($extension, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true) && !in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) { throw new MissionException('mission_upload_format_unsupported', 422); }
            // The content must be what the name says: an SVG image, a font file.
            if ($extension === 'svg' && !in_array($mime, ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'], true)) { throw new MissionException('mission_upload_format_unsupported', 422); }
            if (in_array($extension, MissionMedia::FONT_EXTENSIONS, true) && !(str_starts_with($mime, 'font/') || in_array($mime, ['application/octet-stream', 'application/vnd.ms-opentype', 'application/font-sfnt', 'application/x-font-ttf', 'application/x-font-otf'], true))) { throw new MissionException('mission_upload_format_unsupported', 422); }
            $fingerprint = MissionStore::fingerprint([$name, $sha, $size]);
            $row = null;
            foreach ($this->store->all('input_upload', (string) $workspace->getId()) as $candidate) {
                if ($candidate['owner_id'] === (string) $user->getId() && ($candidate['payload']['fingerprint'] ?? '') === $fingerprint) { $row = $candidate; break; }
            }
            $row ??= $this->store->create('input_upload', (string) $workspace->getId(), (string) $user->getId(), $user->getId() . ':' . $key,
                ['fingerprint' => $fingerprint, 'name' => $name, 'size' => $size, 'sha256' => $sha, 'progress' => 100, 'stage' => 'received']);
            if ($row['payload']['fingerprint'] !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
            if ($row['status'] === 'done') { return $this->result($row, $workspace, $user); }
            $lease = $this->store->claim($row['id'], 300);
            if (!$lease) { throw new MissionException('mission_busy'); }
            try {
                $row = $this->store->get($row['id']);
                if ($row['status'] === 'done') { return $this->result($row, $workspace, $user); }
                $path = 'missions/inputs/' . $workspace->getId() . '/' . $row['id'] . '/' . MissionArtifacts::objectName($name, 'document');
                $row['status'] = 'storing'; $row['payload']['stage'] = 'private_storage'; $row = $this->store->save($row);
                $this->storage->writeStream($path, $stream);
                $row = $this->store->transaction(function () use ($row, $workspace, $user, $name, $path, $size, $mime) {
                    $file = new FileEntity(new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($path), new Url(), new Size($size));
                    $document = new DocumentEntity($workspace, $user, new Model('uploaded-document'), new Title($name));
                    $document->attachFile($file); $document->addMeta('agent_input_mime', $mime);
                    $this->em->persist($file); $this->em->persist($document); $this->em->flush();
                    $row['payload']['source'] = ['type' => 'library_item', 'id' => (string) $document->getId(), 'label' => $name];
                    $row['payload']['stage'] = 'ready'; $row['payload']['completed_at'] = time();
                    $row['status'] = 'done'; return $this->store->save($row);
                });
                return $this->result($row, $workspace, $user);
            } finally { $this->store->release($row['id'], $lease); }
        } finally { fclose($stream); }
    }
    /**
     * Reprend un document préparé pour une demande que personne n'a lancée.
     *
     * Un fichier joint devient un document de la bibliothèque avant la
     * confirmation, parce que c'est le seul moyen de le soumettre au même
     * contrôle d'accès que les autres sources. Refuser la demande doit donc le
     * reprendre, sinon la personne retrouve dans sa bibliothèque des documents
     * qu'elle n'a jamais demandé d'y ranger.
     *
     * Un document qu'une mission utilise déjà n'est jamais retiré : le même
     * fichier, joint deux fois, ne produit qu'un seul enregistrement.
     */
    public function discard(string $transferId, WorkspaceEntity $workspace): void
    {
        try { $row = $this->store->get($transferId, (string) $workspace->getId()); }
        catch (MissionException) { return; }
        if ($row['kind'] !== 'input_upload') { return; }

        $sourceId = (string) ($row['payload']['source']['id'] ?? '');
        if ($sourceId === '' || $this->used($sourceId, (string) $workspace->getId())) { return; }

        try { $document = $this->em->find(DocumentEntity::class, new Id($sourceId)); }
        catch (\Throwable) { $document = null; }
        if ($document instanceof DocumentEntity) {
            foreach ($document->getFiles() as $file) {
                try { $this->storage->delete($file->getObjectKey()->value); } catch (\Throwable) {}
            }
            $this->em->remove($document);
            $this->em->flush();
        }

        $this->store->delete($row['id']);
    }

    /**
     * ponytail: balaye les missions de l'espace ; si leur nombre devient grand,
     * indexer la source plutôt que parcourir.
     */
    private function used(string $sourceId, string $workspace): bool
    {
        foreach ($this->store->all('mission', $workspace) as $mission) {
            foreach ($mission['payload']['sources'] ?? [] as $source) {
                if (($source['id'] ?? null) === $sourceId) { return true; }
            }
        }

        return false;
    }

    private function result(array $row, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->sources([$row['payload']['source']], $workspace, $user);
        return $row['payload']['source'] + ['transfer_id' => $row['id'], 'transfer_status' => $row['status']];
    }
}
