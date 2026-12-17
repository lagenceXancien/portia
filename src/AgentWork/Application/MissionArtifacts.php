<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\{AbstractLibraryItemEntity, ArtifactEntity, CompositionEntity, ConversationEntity, DocumentEntity, ImageEntity, VideoEntity};
use Ai\Domain\ValueObjects\{ArtifactFormat, ArtifactKind, CompositionDetails, Content, Model, State, Title};
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\{FileEntity, ImageFileEntity};
use File\Domain\ValueObjects\{Height, ObjectKey, Size, Storage, Url, Width};
use File\Infrastructure\BlurhashGenerator;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Domain\ValueObjects\Id;

final class MissionArtifacts
{
    public const MAX_BYTES = 1024 * 1024 * 1024;
    public function __construct(private MissionStore $store, private MissionAccess $access,
        private EntityManagerInterface $em, private PrivateStorageInterface $storage, private AgentsClient $client, private ?Provider\ProviderRegistry $providers = null,
        private ?\Shared\Infrastructure\FileSystem\CdnInterface $cdn = null) {}

    /** Ce qu'un fichier de l'Agent donne à voir dans le fil : une image, une vidéo ou un son. */
    private const MEDIA = ['png' => 'image', 'jpg' => 'image', 'jpeg' => 'image', 'webp' => 'image', 'gif' => 'image',
        'mp4' => 'video', 'mov' => 'video', 'webm' => 'video', 'mp3' => 'audio', 'wav' => 'audio', 'm4a' => 'audio', 'aac' => 'audio', 'ogg' => 'audio'];

    /**
     * Le nom sous lequel le fichier est rangé. Le titre garde les accents ;
     * la clé de stockage n'accepte que l'ASCII (ObjectKey), et un « synthèse.md »
     * bloquait la demande à chaque passage.
     */
    public static function objectName(string $name, string $fallback): string
    {
        $ascii = transliterator_transliterate('Any-Latin; Latin-ASCII', $name) ?: '';
        return trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $ascii), '-') ?: $fallback;
    }

    /** A version follows a source item with the same output name, never the job's position in the chat. */
    public static function provenance(MissionStore $store, array $mission, array $row, string $name): array
    {
        $sources = [];
        foreach ($mission['payload']['sources'] ?? [] as $source) {
            if (($source['type'] ?? '') === 'library_item' && !empty($source['id'])) { $sources[(string) $source['id']] = true; }
        }
        $previous = null;
        if ($sources !== []) {
            foreach ($store->all('artifact', $mission['workspace_id']) as $candidate) {
                $payload = $candidate['payload'];
                $items = array_filter([$payload['canvas_artifact_id'] ?? null, $payload['document_id'] ?? null, $payload['library_item_id'] ?? null]);
                if ($candidate['id'] === $row['id'] || $candidate['status'] !== 'done' || !array_intersect_key($sources, array_flip($items))
                    || basename(str_replace('\\', '/', (string) ($payload['path'] ?? ''))) !== $name) { continue; }
                $previous = $candidate;
                break;
            }
        }
        return ['format' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'version' => $previous ? (int) ($previous['payload']['version'] ?? 1) + 1 : 1,
            'lineage_id' => $previous['payload']['lineage_id'] ?? $previous['id'] ?? $row['id'],
            'previous_artifact_id' => $previous['id'] ?? null,
            'source_item_id' => $previous ? (string) array_values(array_intersect(
                [$previous['payload']['canvas_artifact_id'] ?? null, $previous['payload']['document_id'] ?? null, $previous['payload']['library_item_id'] ?? null],
                array_keys($sources)))[0] : null];
    }

    /** Mirror readable agent text into this conversation's existing Canvas pane. */
    private function canvasDocument(array $mission, array $row, string $name, string $content, array $provenance): array
    {
        $conversationId = $mission['payload']['conversation_id'] ?? null;
        if (!$conversationId) { return []; }
        $conversation = $this->em->find(ConversationEntity::class, new Id((string) $conversationId));
        if (!$conversation instanceof ConversationEntity
            || (string) $conversation->getWorkspace()->getId() !== (string) $mission['workspace_id']
            || (string) $conversation->getUser()->getId() !== (string) $mission['owner_id']) { return []; }
        $canvas = null;
        if (!empty($provenance['previous_artifact_id'])) {
            $previous = $this->store->get($provenance['previous_artifact_id'], $mission['workspace_id']);
            if (!empty($previous['payload']['canvas_artifact_id'])) {
                $candidate = $this->em->find(ArtifactEntity::class, new Id($previous['payload']['canvas_artifact_id']));
                if ($candidate instanceof ArtifactEntity && $candidate->getConversation()?->getId()->equals($conversation->getId())) { $canvas = $candidate; }
            }
        }
        if ($canvas) { $canvas->setContent(new Content($content)); }
        else {
            [$workspace, $owner] = $this->access->identities($mission, false);
            $canvas = new ArtifactEntity($workspace, $owner, new Model($mission['payload']['configuration']['model']),
                'agent-' . str_replace('-', '', $row['id']), new Title($name), ArtifactFormat::MARKDOWN,
                new Content($content), ArtifactKind::DOCUMENT, conversation: $conversation);
            $canvas->addMeta('agent_mission_id', $mission['id']);
            $canvas->addMeta('agent_artifact_id', $row['id']);
            // The deliverable is already in the work's folder: its chat copy stays in the conversation (essai 15/12, two items).
            if ($this->folder($mission) === null) { (new \Ai\Application\Services\ChatCreationFiler($this->em))->file($conversation, $canvas, $owner); }
            $this->em->persist($canvas);
        }
        $this->em->flush();
        return ['canvas_artifact_id' => (string) $canvas->getId(), 'canvas_version' => $canvas->getVersion()];
    }

    /** Make an older text deliverable available in the chat Canvas on first opening. */
    public function ensureCanvas(array $mission, array $artifact): array
    {
        return $this->store->transaction(function () use ($mission, $artifact) {
            $row = $this->store->get($artifact['id'], $mission['workspace_id']);
            if ($row['parent_id'] !== $mission['id'] || $row['status'] !== 'done') { throw new MissionException('artifact_not_found', 404); }
            if (!empty($row['payload']['canvas_artifact_id'])) {
                return ['id' => $row['payload']['canvas_artifact_id'], 'version' => $row['payload']['canvas_version'] ?? 1];
            }
            $name = basename(str_replace('\\', '/', (string) ($row['payload']['path'] ?? '')));
            $key = $row['payload']['object_key'] ?? null;
            if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['md', 'txt'], true) || !$key
                || (int) ($row['payload']['size_bytes'] ?? 0) > 2 * 1024 * 1024) { throw new MissionException('canvas_format_unsupported', 422); }
            try { $content = $this->storage->read($key); }
            catch (\Throwable) { throw new MissionException('artifact_not_available', 404); }
            if (!is_string($content) || strlen($content) > 2 * 1024 * 1024 || !mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
                throw new MissionException('canvas_format_unsupported', 422);
            }
            $provenance = self::provenance($this->store, $mission, $row, $name);
            $canvas = $this->canvasDocument($mission, $row, $name, $content, $provenance);
            if (!$canvas) { throw new MissionException('canvas_unavailable', 422); }
            $row['payload'] += $provenance + $canvas;
            $row['payload']['editable'] = true;
            $this->store->save($row);
            return ['id' => $canvas['canvas_artifact_id'], 'version' => $canvas['canvas_version']];
        });
    }

    /** Reuse an already-captured deliverable of the same mission with identical filename and content hash. */
    private function existingDeliverable(array $mission, string $name, string $sha256): ?array
    {
        $needle = mb_strtolower($name);
        foreach ($this->store->all('artifact', $mission['workspace_id'], $mission['id']) as $candidate) {
            if (($candidate['status'] ?? '') !== 'done') { continue; }
            $payload = $candidate['payload'] ?? [];
            if (empty($payload['url']) || ($payload['sha256'] ?? '') !== $sha256) { continue; }
            $existingName = basename(str_replace('\\', '/', (string) ($payload['path'] ?? '')));
            if (mb_strtolower($existingName) === $needle) { return $candidate; }
        }
        return null;
    }

    public function capture(array $mission, array $artifact): array
    {
        $id = $this->client->id($artifact['id']);
        // Un fichier que l'Agent a gardé pour la suite (keep_output) est déjà une prise : pas un livrable.
        if ($this->store->byKey('kept_output', $mission['workspace_id'], $mission['id'] . ':' . $id)) { return []; }
        $existingByKey = $this->store->byKey('artifact', $mission['workspace_id'], $mission['id'] . ':' . $id);
        if ($existingByKey && ($existingByKey['status'] ?? '') === 'done') { return $existingByKey; }
        // Une minute de film en 4K dépasse 200 Mo (t15, 30/09) : les workers lisent le fichier en mémoire, sans limite côté CLI.
        if ((int) ($artifact['size_bytes'] ?? -1) < 0 || $artifact['size_bytes'] > self::MAX_BYTES) { throw new MissionException('artifact_size_unsupported'); }
        if (\AgentWork\Domain\Provider::mission($mission) === \AgentWork\Domain\Provider::ANTHROPIC && !$this->providers) { throw new MissionException('provider_adapter_unavailable'); }
        $provider = $this->providers?->forMission($mission) ?? new \AgentWork\Infrastructure\OpenAi\SessionProvider($this->client);
        $stream = $provider->downloadArtifact($mission['payload']['session_id'], $id);
        $size = fstat($stream)['size'];
        if ($size !== (int) $artifact['size_bytes']) { fclose($stream); throw new MissionException('artifact_size_mismatch'); }
        $hash = hash_init('sha256'); hash_update_stream($hash, $stream); $sha256 = hash_final($hash); rewind($stream);
        $name = preg_replace('/[^\pL\pN._-]+/u', '-', basename(str_replace('\\', '/', (string) $artifact['path']))) ?: 'artifact.bin';
        if (($duplicate = $this->existingDeliverable($mission, $name, $sha256)) !== null) {
            fclose($stream);
            return $duplicate;
        }
        $row = $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $id,
            ['provider_id' => $id, 'path' => (string) $artifact['path'], 'turn_id' => $artifact['turn_id'] ?? null], $mission['id']);
        if ($row['status'] === 'done') { fclose($stream); return $row; }
        // Un film, une image ou un son monté dans le bac à sable devient une prise de la
        // Bibliothèque, comme celles du Studio : il se regarde dans le fil (CDN, sans jeton),
        // se reprend au Studio et se choisit plus tard dans le chat (23/09).
        $bytes = null;
        if (isset(self::MEDIA[strtolower(pathinfo($name, PATHINFO_EXTENSION))]) && $this->cdn !== null) {
            // ponytail: en mémoire (≤ 1 Go, borné plus haut) ; passer en flux si des films plus lourds arrivent.
            try { $bytes = (string) stream_get_contents($stream); } finally { fclose($stream); }
            $done = $this->store->transaction(function () use ($mission, $row, $name, $bytes, $sha256) {
                $take = $this->take($mission, $name, $bytes);
                if ($take === null) { return null; }
                $file = $take->getOutputFile();
                $row['payload'] += ['library_item_id' => (string) $take->getId(), 'kind' => self::kind($take),
                    'url' => (string) $file->getUrl()->value, 'size_bytes' => strlen($bytes), 'sha256' => $sha256]
                    + ($file instanceof ImageFileEntity ? ['width' => $file->getWidth()->value, 'height' => $file->getHeight()->value] : []);
                $row['payload'] += self::provenance($this->store, $mission, $row, $name);
                $row['status'] = 'done';
                return $this->store->save($row);
            });
            if ($done !== null) { return $done; }
        }
        // Le reste (et ce qui n'a d'image, de vidéo ou de son que le nom) : un document privé.
        // Keep a bounded, valid text representation for the existing editor.
        // The attached file remains the immutable original download.
        $editableText = null;
        if ($bytes === null && $size <= 2 * 1024 * 1024 && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['md', 'txt'], true)) {
            $candidate = stream_get_contents($stream);
            if (is_string($candidate) && mb_check_encoding($candidate, 'UTF-8') && !str_contains($candidate, "\0")) {
                $editableText = $candidate;
            }
            rewind($stream);
        }
        $path = 'missions/' . $mission['workspace_id'] . '/' . $row['id'] . '/' . self::objectName($name, 'artifact.bin');
        if ($bytes !== null) { $this->storage->write($path, $bytes); }
        else { try { $this->storage->writeStream($path, $stream); } finally { fclose($stream); } }
        return $this->store->transaction(function () use ($mission, $row, $path, $size, $sha256, $name, $editableText) {
            [$workspace, $owner] = $this->access->identities($mission, false);
            $file = new FileEntity(new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($path), new Url(), new Size($size));
            $document = new DocumentEntity($workspace, $owner, new Model($mission['payload']['configuration']['model']), new Title($name));
            $document->attachFile($file);
            $document->addMeta('agent_mission_id', $mission['id']);
            (new \Ai\Application\Services\ChatCreationFiler($this->em))->fileIn($this->folder($mission), $document, $owner);
            $document->setContent(new Content($editableText ?? 'Livrable : ' . $name));
            $this->em->persist($file); $this->em->persist($document); $this->em->flush();
            $row['payload'] += ['file_id' => (string) $file->getId(), 'document_id' => (string) $document->getId(),
                'object_key' => $path, 'size_bytes' => $size, 'sha256' => $sha256,
                'url' => '/api/library/documents/' . $document->getId() . '/files/' . $file->getId() . '/content',
                'editable' => $editableText !== null];
            $provenance = self::provenance($this->store, $mission, $row, $name);
            $row['payload'] += $provenance;
            if ($editableText !== null) { $row['payload'] += $this->canvasDocument($mission, $row, $name, $editableText, $provenance); }
            $row['status'] = 'done';
            return $this->store->save($row);
        });
    }

    /**
     * Une image, une vidéo ou un son écrit par l'Agent, rangé dans la Bibliothèque comme une
     * prise de ce travail : le Studio, le sélecteur du chat et les générations le reprennent.
     * Le type se lit dans les octets ; autre chose rend null.
     */
    public function take(array $mission, string $name, string $bytes): ?AbstractLibraryItemEntity
    {
        $kind = explode('/', strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)))[0];
        $image = $kind === 'image' ? @imagecreatefromstring($bytes) : null;
        if ($this->cdn === null || !in_array($kind, ['image', 'video', 'audio'], true) || $image === false) { return null; }
        [$workspace, $owner] = $this->access->identities($mission, false);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: match ($kind) { 'image' => 'png', 'video' => 'mp4', default => 'mp3' };
        $path = $this->cdn->generatePath($extension, $workspace, $owner);
        $this->cdn->write($path, $bytes);
        $at = [new Storage($this->cdn->getAdapterLookupKey()), new ObjectKey($path), new Url($this->cdn->getUrl($path)), new Size(strlen($bytes))];
        $model = new Model($mission['payload']['configuration']['model']);
        $title = new Title(mb_substr($name, 0, 100));
        if ($image) {
            [$width, $height] = [imagesx($image), imagesy($image)];
            $file = new ImageFileEntity(...$at, ...[new Width($width), new Height($height), BlurhashGenerator::generateBlurHash($image, $width, $height)]);
            $take = new ImageEntity($workspace, $owner, $model);
            $take->setOutputFile($file);
        } elseif ($kind === 'video') {
            $file = new FileEntity(...$at);
            $take = new VideoEntity($workspace, $owner, $model);
            $take->setOutputFile($file);
        } else {
            $file = new FileEntity(...$at);
            $take = new CompositionEntity($workspace, $owner, $model, $title, new CompositionDetails(), $file);
        }
        $take->setTitle($title);
        $take->setState(State::COMPLETED);
        $take->addMeta('agent_mission_id', $mission['id']);
        $take->addMeta('agent_output', $name);
        (new \Ai\Application\Services\ChatCreationFiler($this->em))->fileIn($this->folder($mission), $take, $owner);
        $this->em->persist($file); $this->em->persist($take); $this->em->flush();

        return $take;
    }

    /**
     * The light copy of a rendered film, watched in the app (t24 step 7), beside the film it lightens;
     * the take keeps the original for delivery. ponytail: the copy is not among the take's files, so
     * deleting the film from the Library leaves it on the CDN; list it with the take's files if films get deleted.
     */
    public function lightCopy(array $mission, AbstractLibraryItemEntity $take, string $bytes): void
    {
        if ($this->cdn === null) { return; }
        [$workspace, $owner] = $this->access->identities($mission, false);
        $path = $this->cdn->generatePath('mp4', $workspace, $owner);
        $this->cdn->write($path, $bytes);
        $take->addMeta('light_url', $this->cdn->getUrl($path));
        $this->em->flush();
    }

    /**
     * A LUT the person brings to the edit (t16 lot 3): a .cube file kept as a private document of
     * this work, so the timeline names it like any take. Anything but a 3D LUT is refused.
     */
    public function lut(array $mission, string $name, string $bytes): DocumentEntity
    {
        if (strlen($bytes) > 8 * 1024 * 1024 || !preg_match('/^\s*LUT_3D_SIZE\s+(\d+)\s*$/mi', $bytes, $size) || (int) $size[1] < 2 || (int) $size[1] > 65 || str_contains($bytes, "\0")) {
            throw new MissionException('timeline_lut_invalid', 422, 'Ce fichier n’est pas une LUT .cube en 3D (LUT_3D_SIZE de 2 à 65, 8 Mo au plus).');
        }
        $name = self::objectName(pathinfo($name, PATHINFO_FILENAME), 'look') . '.cube';
        $path = 'missions/' . $mission['workspace_id'] . '/' . $mission['id'] . '/luts/' . bin2hex(random_bytes(4)) . '-' . $name;
        $this->storage->write($path, $bytes);
        [$workspace, $owner] = $this->access->identities($mission, false);
        $file = new FileEntity(new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($path), new Url(), new Size(strlen($bytes)));
        $document = new DocumentEntity($workspace, $owner, new Model($mission['payload']['configuration']['model']), new Title($name));
        $document->attachFile($file);
        $document->addMeta('agent_mission_id', $mission['id']);
        $document->addMeta('timeline_lut', true);
        $document->setContent(new Content('LUT : ' . $name));
        $this->em->persist($file); $this->em->persist($document); $this->em->flush();
        return $document;
    }

    /**
     * A typeface the person brings to the edit (t24): kept as a private document of this work, like a LUT,
     * so its titles can be drawn in it. Anything but a TrueType, OpenType or WOFF font is refused.
     */
    public function font(array $mission, string $name, string $bytes): DocumentEntity
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (strlen($bytes) > 20 * 1024 * 1024 || !in_array($extension, MissionMedia::FONT_EXTENSIONS, true)
            || !(str_starts_with($mime, 'font/') || in_array($mime, ['application/octet-stream', 'application/vnd.ms-opentype', 'application/font-sfnt', 'application/x-font-ttf', 'application/x-font-otf'], true))) {
            throw new MissionException('timeline_font_invalid', 422, 'Ce fichier n’est pas une police (.ttf, .otf, .woff, .woff2, 20 Mo au plus).');
        }
        $name = self::objectName(pathinfo($name, PATHINFO_FILENAME), 'police') . '.' . $extension;
        $path = 'missions/' . $mission['workspace_id'] . '/' . $mission['id'] . '/fonts/' . bin2hex(random_bytes(4)) . '-' . $name;
        $this->storage->write($path, $bytes);
        [$workspace, $owner] = $this->access->identities($mission, false);
        $file = new FileEntity(new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($path), new Url(), new Size(strlen($bytes)));
        $document = new DocumentEntity($workspace, $owner, new Model($mission['payload']['configuration']['model']), new Title($name));
        $document->attachFile($file);
        $document->addMeta('agent_mission_id', $mission['id']);
        $document->addMeta('timeline_font', true);
        $document->setContent(new Content('Police : ' . $name));
        $this->em->persist($file); $this->em->persist($document); $this->em->flush();
        return $document;
    }

    public static function kind(AbstractLibraryItemEntity $take): string
    {
        return match (true) { $take instanceof ImageEntity => 'image', $take instanceof VideoEntity => 'video', default => 'audio' };
    }

    /**
     * Le dossier du travail, s'il y en a un : un livrable y est rangé avec
     * ses autres pièces, au lieu de ne vivre que dans la bibliothèque.
     */
    /** An Agent's text deliverable already in this folder under this exact name, still in use. */
    private function sameDeliverable(?\WorkFolder\Domain\Entities\WorkFolderEntity $folder, string $name): ?DocumentEntity
    {
        if ($folder === null) { return null; }
        foreach ($this->em->getRepository(DocumentEntity::class)->findBy(['workFolder' => $folder, 'title.value' => $name], ['createdAt' => 'DESC'], 5) as $doc) {
            if ($doc instanceof DocumentEntity && !$doc->isTrashed() && $doc->getMeta('agent_mission_id') !== null) { return $doc; }
        }
        return null;
    }

    private function folder(array $mission): ?\WorkFolder\Domain\Entities\WorkFolderEntity
    {
        foreach ($mission['payload']['sources'] ?? [] as $source) {
            if (($source['type'] ?? '') !== 'work_folder') { continue; }
            $folder = $this->em->find(\WorkFolder\Domain\Entities\WorkFolderEntity::class, new \Shared\Domain\ValueObjects\Id((string) $source['id']));
            if ($folder instanceof \WorkFolder\Domain\Entities\WorkFolderEntity
                && (string) $folder->getWorkspace()->getId() === (string) $mission['workspace_id']) { return $folder; }
        }
        return null;
    }

    /**
     * The project's subfolder of this name (essai 17/12): an Agent could only leave its work at the root, then asked
     * the person to approve moves that failed one after the other.
     */
    private function subfolder(array $mission, ?\WorkFolder\Domain\Entities\WorkFolderEntity $root, string $name): ?\WorkFolder\Domain\Entities\WorkFolderEntity
    {
        if ($root === null || $name === '' || ProjectDocuments::bare($name) === ProjectDocuments::bare($root->getName())) { return $root; }
        [$workspace, $owner] = $this->access->identities($mission, false);
        $names = [];
        for ($folders = [$root], $i = 0; $i < count($folders) && $i < 100; ++$i) {
            foreach ($folders[$i]->getChildren() as $child) {
                if ($child->isTrashed()) { continue; }
                $folders[] = $child;
                try { $this->access->sources([['type' => 'work_folder', 'id' => (string) $child->getId()]], $workspace, $owner); } catch (MissionException) { continue; }
                if (ProjectDocuments::bare($child->getName()) === ProjectDocuments::bare($name)) { return $child; }
                $names[] = $child->getName();
            }
        }
        throw new MissionException('deliverable_folder_unknown', 422, 'Pas de sous-dossier « ' . $name . ' ». Sous-dossiers : ' . (implode(', ', $names) ?: 'aucun') . '. Redépose avec un de ces noms, ou sans « folder ».');
    }

    public function text(array $mission, string $key, string $text): array
    {
        return $this->store->transaction(function () use ($mission, $key, $text) {
            $row = $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':text:' . $key, [], $mission['id']);
            if ($row['status'] === 'done') { return $row; }
            [$workspace, $owner] = $this->access->identities($mission, false);
            $doc = new DocumentEntity($workspace, $owner, new Model($mission['payload']['configuration']['model']), new Title(mb_substr($mission['payload']['prompt'], 0, 100)));
            $doc->setContent(new Content($text));
            $doc->addMeta('agent_mission_id', $mission['id']);
            $folder = ($mission['payload']['created_by_trigger'] ?? '') === 'process' ? $this->folder($mission) : null;
            if ($folder !== null) {
                // A process has no conversation to answer in (recette 11/12: the report of an Agent step was read by
                // nobody): it is filed in the project, named after its Agent, for the people and Agents that go on.
                $label = trim((string) ($mission['payload']['configuration']['agent_label'] ?? ''));
                if ($label !== '') { $doc->setTitle(new Title(mb_substr($label, 0, 100))); }
                (new \Ai\Application\Services\ChatCreationFiler($this->em))->fileIn($folder, $doc, $owner);
            } else {
                // La réponse vit dans la conversation ; la Bibliothèque ne liste que les livrables (22/09).
                $doc->addMeta('agent_answer', true);
            }
            $this->em->persist($doc); $this->em->flush();
            $row['payload'] = ['document_id' => (string) $doc->getId(), 'sha256' => hash('sha256', $text)];
            $row['status'] = 'done';
            return $this->store->save($row);
        });
    }
    public function rendered(array $mission, string $key, string $name, string $bytes, string $subfolder = ''): array
    {
        return $this->store->transaction(function () use ($mission, $key, $name, $bytes, $subfolder) {
            $existingByKey = $this->store->byKey('artifact', $mission['workspace_id'], $mission['id'] . ':render:' . $key);
            if ($existingByKey && ($existingByKey['status'] ?? '') === 'done') { return $existingByKey; }
            $name = preg_replace('/[^\pL\pN._-]+/u', '-', basename($name)) ?: 'document';
            $sha256 = hash('sha256', $bytes);
            $root = $this->folder($mission);
            $folder = $this->subfolder($mission, $root, $subfolder);
            if ($folder === $root && ($duplicate = $this->existingDeliverable($mission, $name, $sha256)) !== null) { return $duplicate; }
            $row = $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':render:' . $key, [], $mission['id']);
            if ($row['status'] === 'done') { return $row; }
            $path = 'missions/' . $mission['workspace_id'] . '/' . $row['id'] . '/' . self::objectName($name, 'document');
            $this->storage->write($path, $bytes);
            [$workspace, $owner] = $this->access->identities($mission, false);
            $file = new FileEntity(new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($path), new Url(), new Size(strlen($bytes)));
            $editable = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['md', 'txt'], true)
                && mb_check_encoding($bytes, 'UTF-8') && !str_contains($bytes, "\0");
            // Essai 15/12: the same file deposited again in the folder is its new version, not a second item;
            // the one before stays in the document's history.
            $doc = $editable ? $this->sameDeliverable($folder, $name) ?? ($folder === $root ? null : $this->sameDeliverable($root, $name)) : null;
            $revisions = new \Ai\Application\Services\EditorDocumentRevisionService($this->em);
            if ($doc !== null) { $revisions->record($doc, $owner, 'agent'); }
            $doc ??= new DocumentEntity($workspace, $owner, new Model($mission['payload']['configuration']['model']), new Title($name));
            $doc->setContent(new Content($editable ? $bytes : 'Livrable : ' . $name));
            $doc->attachFile($file); $doc->addMeta('agent_mission_id', $mission['id']); (new \Ai\Application\Services\ChatCreationFiler($this->em))->fileIn($folder, $doc, $owner); $this->em->persist($file); $this->em->persist($doc);
            if ($editable) { $revisions->record($doc, $owner, 'agent'); }
            $this->em->flush();
            $row['payload'] = ['document_id' => (string) $doc->getId(), 'file_id' => (string) $file->getId(), 'path' => $name,
                'object_key' => $path, 'sha256' => $sha256, 'size_bytes' => strlen($bytes),
                'url' => '/api/library/documents/' . $doc->getId() . '/files/' . $file->getId() . '/content', 'editable' => $editable];
            $provenance = self::provenance($this->store, $mission, $row, $name);
            $row['payload'] += $provenance;
            if ($editable) { $row['payload'] += $this->canvasDocument($mission, $row, $name, $bytes, $provenance); }
            $row['status'] = 'done'; return $this->store->save($row);
        });
    }
}
