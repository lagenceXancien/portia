<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Application\CommandHandlers\UpdateArtifactCommandHandler;
use Ai\Application\Services\ChatCreationFiler;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Entities\{AbstractLibraryItemEntity, ArtifactEntity, CompositionEntity, ConversationEntity, DocumentEntity, ImageEntity, VideoEntity};
use Ai\Domain\Exceptions\ArtifactEditFailedException;
use Ai\Domain\ValueObjects\{ArtifactFormat, ArtifactKind, CompositionDetails, Content, Model, State, Title};
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\{FileEntity, ImageFileEntity};
use File\Domain\ValueObjects\{Height, ObjectKey, Size, Storage, Url, Width};
use File\Infrastructure\BlurhashGenerator;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class MissionArtifacts
{
    public const MAX_BYTES = 1024 * 1024 * 1024;

    /** Seconds a file just saved in the sandbox takes to reach the provider's list: one to three (24/12). */
    public int $settling = 3;

    public function __construct(private MissionStore $store, private MissionAccess $access,
        private EntityManagerInterface $em, private PrivateStorageInterface $storage, private AgentsClient $client, private ?Provider\ProviderRegistry $providers = null,
        private ?\Shared\Infrastructure\FileSystem\CdnInterface $cdn = null,
        private ?DocumentReader $reader = null) {}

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

    /** The name a deliverable goes by, whatever folder its file comes from: as the Agent wrote it, spaces included. */
    private static function nameOf(string $path, string $fallback): string
    {
        $name = preg_replace('/[^\pL\pN ._()\'’,&+-]+/u', '-', basename(str_replace('\\', '/', $path)));

        return trim((string) $name) ?: $fallback;
    }

    /** A text goes by its title, « Proposition de prix Marc », not by a file's name, « ….md » (25/12). */
    public static function titleOf(string $name): string
    {
        return preg_replace('/\.(?:md|txt)$/i', '', $name) ?: $name;
    }

    /** Whether this is the file of that name: « Facture Marc.docx » and « facture-marc.docx » are the same one. */
    private static function isNamed(string $path, string $name): bool
    {
        [$one, $other] = array_map(
            static fn (string $file): string => strtolower(
                self::objectName(self::titleOf(self::nameOf($file, '')), $file),
            ),
            [$path, $name],
        );

        return $one === $other;
    }

    /** What this work handed over last under this name. */
    private static function latest(MissionStore $store, array $mission, string $name, string $except = ''): ?array
    {
        foreach ($store->all('artifact', $mission['workspace_id'], $mission['id']) as $candidate) {
            if (
                $candidate['id'] !== $except && $candidate['status'] === 'done' && !empty($candidate['payload']['url'])
                && self::isNamed((string) ($candidate['payload']['path'] ?? ''), $name)
            ) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * A version follows what this work already handed over under that name, or a source item with the same output
     * name; never the job's position in the chat.
     */
    public static function provenance(MissionStore $store, array $mission, array $row, string $name): array
    {
        $sources = [];
        foreach ($mission['payload']['sources'] ?? [] as $source) {
            if (($source['type'] ?? '') === 'library_item' && !empty($source['id'])) { $sources[(string) $source['id']] = true; }
        }
        $previous = self::latest($store, $mission, $name, (string) ($row['id'] ?? ''));
        if ($previous === null && $sources !== []) {
            foreach ($store->all('artifact', $mission['workspace_id']) as $candidate) {
                $payload = $candidate['payload'];
                $items = array_filter([$payload['canvas_artifact_id'] ?? null, $payload['document_id'] ?? null, $payload['library_item_id'] ?? null]);
                if (
                    $candidate['id'] === ($row['id'] ?? null) || $candidate['status'] !== 'done'
                    || !array_intersect_key($sources, array_flip($items))
                    || !self::isNamed((string) ($payload['path'] ?? ''), $name)
                ) {
                    continue;
                }
                $previous = $candidate;
                break;
            }
        }
        return ['format' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'version' => $previous ? (int) ($previous['payload']['version'] ?? 1) + 1 : 1,
            'lineage_id' => $previous['payload']['lineage_id'] ?? $previous['id'] ?? $row['id'] ?? null,
            'previous_artifact_id' => $previous['id'] ?? null,
            'source_item_id' => $previous ? array_values(array_intersect(
                [$previous['payload']['canvas_artifact_id'] ?? null, $previous['payload']['document_id'] ?? null, $previous['payload']['library_item_id'] ?? null],
                array_keys($sources)))[0] ?? null : null];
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
                'agent-' . str_replace('-', '', $row['id']), new Title(self::titleOf($name)), ArtifactFormat::MARKDOWN,
                new Content($content), ArtifactKind::DOCUMENT, conversation: $conversation);
            $canvas->addMeta('agent_mission_id', $mission['id']);
            $canvas->addMeta('agent_artifact_id', $row['id']);
            // The deliverable is already in the work's folder: its chat copy stays in the conversation (essai 15/12, two items).
            if ($this->folder($mission) === null) {
                (new ChatCreationFiler($this->em))->file($conversation, $canvas, $owner);
            }
            $this->em->persist($canvas);
        }
        $this->em->flush();
        return ['canvas_artifact_id' => (string) $canvas->getId(), 'canvas_version' => $canvas->getVersion()];
    }

    /**
     * A text deliverable in the chat's Canvas: the latest version as it stands today, a former one as it was handed
     * over. An older one is brought there on first opening.
     */
    public function ensureCanvas(array $mission, array $artifact, UserEntity $by): array
    {
        return $this->store->transaction(function () use ($mission, $artifact, $by) {
            $row = $this->store->get($artifact['id'], $mission['workspace_id']);
            if ($row['parent_id'] !== $mission['id'] || $row['status'] !== 'done') { throw new MissionException('artifact_not_found', 404); }
            $shown = $row['payload']['canvas_artifact_id'] ?? null;
            if ($shown) {
                $version = $row['payload']['canvas_version'] ?? 1;
                if (($this->lastShown($shown)['id'] ?? null) === $row['id']) {
                    $this->inStep($row, $by);
                    $version = $this->em->find(ArtifactEntity::class, new Id($shown))?->getVersion() ?? $version;
                }

                return ['id' => $shown, 'version' => $version];
            }
            $name = basename(str_replace('\\', '/', (string) ($row['payload']['path'] ?? '')));
            $key = $row['payload']['object_key'] ?? null;
            if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['md', 'txt'], true) || !$key
                || (int) ($row['payload']['size_bytes'] ?? 0) > 2 * 1024 * 1024) { throw new MissionException('canvas_format_unsupported', 422); }
            $document = isset($row['payload']['document_id'])
                ? $this->em->find(DocumentEntity::class, new Id((string) $row['payload']['document_id'])) : null;
            try {
                // The person's corrections count: the file is only what was handed over.
                $content = $document instanceof DocumentEntity && $document->getSourceFile() === null
                    ? (string) $document->getContent()->value
                    : $this->storage->read($key);
            } catch (\Throwable) {
                throw new MissionException('artifact_not_available', 404);
            }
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
        foreach ($this->store->all('artifact', $mission['workspace_id'], $mission['id']) as $candidate) {
            if (($candidate['status'] ?? '') !== 'done') { continue; }
            $payload = $candidate['payload'] ?? [];
            if (empty($payload['url']) || ($payload['sha256'] ?? '') !== $sha256) { continue; }
            if (self::isNamed((string) ($payload['path'] ?? ''), $name)) { return $candidate; }
        }
        return null;
    }

    /** A file of the sandbox, handed over: under the project's subfolder of that name when one is given. */
    public function capture(array $mission, array $artifact, string $subfolder = ''): array
    {
        $id = $this->client->id($artifact['id']);
        // Un fichier que l'Agent a gardé pour la suite (keep_output) est déjà une prise : pas un livrable.
        if ($this->store->byKey('kept_output', $mission['workspace_id'], $mission['id'] . ':' . $id)) { return []; }
        $existingByKey = $this->store->byKey('artifact', $mission['workspace_id'], $mission['id'] . ':' . $id);
        if ($existingByKey && ($existingByKey['status'] ?? '') === 'done') { return $existingByKey; }
        // Une minute de film en 4K dépasse 200 Mo (t15, 30/09) : les workers lisent le fichier en mémoire, sans limite côté CLI.
        if ((int) ($artifact['size_bytes'] ?? -1) < 0 || $artifact['size_bytes'] > self::MAX_BYTES) { throw new MissionException('artifact_size_unsupported'); }
        $folder = $this->subfolder($mission, $this->folder($mission), $subfolder);
        $stream = $this->provider($mission)->downloadArtifact($mission['payload']['session_id'], $id);
        $size = fstat($stream)['size'];
        if ($size !== (int) $artifact['size_bytes']) { fclose($stream); throw new MissionException('artifact_size_mismatch'); }
        $hash = hash_init('sha256'); hash_update_stream($hash, $stream); $sha256 = hash_final($hash); rewind($stream);
        $name = self::nameOf((string) $artifact['path'], 'artifact.bin');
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
            $done = $this->store->transaction(function () use ($mission, $row, $name, $bytes, $sha256, $folder) {
                $take = $this->take($mission, $name, $bytes, $folder);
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
        $file = new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey($path),
            new Url(),
            new Size($size),
        );

        return $this->store->transaction(
            fn (): array => $this->handOver($mission, $row, $name, $file, $sha256, $editableText, $folder),
        );
    }

    /**
     * Whether this file of the sandbox is only the draft of what the work already handed over by the action, under
     * the same name: it is not its next version.
     */
    public function draft(array $mission, array $file): bool
    {
        $latest = self::latest($this->store, $mission, self::nameOf((string) $file['path'], ''));

        return $latest !== null && !isset($latest['payload']['provider_id']);
    }

    /**
     * The file the Agent saved under this name in its output folder, handed over at once; null when it is not there.
     * A file saved again comes under a new id, and its former one stays listed for a moment: the new one is waited for.
     */
    public function saved(array $mission, string $filename, string $subfolder = ''): ?array
    {
        $before = $mission['payload']['session_base']['files'] ?? [];
        $found = null;
        for ($try = 0; $try < 3; $try++) {
            sleep($this->settling);
            foreach ($this->provider($mission)->files($mission['payload']['session_id']) as $file) {
                if (!self::isNamed((string) $file['path'], $filename)) {
                    continue;
                }
                $found = $file;
                $key = $mission['id'] . ':' . $file['id'];
                if (
                    !in_array($file['id'], $before, true)
                    && $this->store->byKey('artifact', $mission['workspace_id'], $key) === null
                ) {
                    break 2;
                }
            }
        }

        return $found === null ? null : $this->capture($mission, $found, $subfolder);
    }

    /**
     * The text of a deliverable already handed over, with the Agent's exact replacements made to it as it stands
     * today: what the person corrected since is kept.
     *
     * @param list<array{old_string:string,new_string:string}> $edits
     */
    public function corrected(array $mission, string $name, array $edits): string
    {
        $name = self::nameOf($name, 'document');
        $previousId = self::provenance($this->store, $mission, [], $name)['previous_artifact_id'];
        $previous = $previousId === null ? null : $this->store->get($previousId, $mission['workspace_id']);
        if ($previous !== null) {
            $this->inStep($previous, $this->access->identities($mission, false)[1]);
        }
        $document = $this->documentBefore($mission, $previous, $this->folder($mission), $name);
        if ($document === null) {
            throw new MissionException('deliverable_unknown', 422, 'Aucun livrable « ' . $name . ' » n’a encore été '
                . 'remis ici : remets-le entier, avec « content » ou depuis ton dossier de sortie.');
        }
        $file = $document->getSourceFile();
        if ($file !== null && !in_array(strtolower($file->getExtension()), MissionTools::DELIVERABLE_TYPES, true)) {
            throw new MissionException('deliverable_not_a_text', 422, '« ' . $name . ' » n’est pas un texte : corrige '
                . 'le fichier dans ton dossier de sortie, puis remets-le sous le même nom.');
        }
        $text = $file === null
            ? (string) $document->getContent()->value
            : $this->storage->read($file->getObjectKey()->value);
        try {
            return UpdateArtifactCommandHandler::applyEdits($text, $edits);
        } catch (ArtifactEditFailedException $error) {
            throw new MissionException('deliverable_edit_failed', 422, $error->getMessage()
                . "\nTexte actuel de « " . $name . " » :\n" . mb_substr($text, 0, 50000));
        }
    }

    /** The latest version of the deliverable this copy of the chat shows. */
    public function lastShown(string $canvasId): ?array
    {
        $last = null;
        foreach ($this->store->referencing('artifact', $canvasId) as $row) {
            if (
                ($row['payload']['canvas_artifact_id'] ?? null) === $canvasId
                && ($row['payload']['canvas_version'] ?? 1) >= ($last['payload']['canvas_version'] ?? 1)
            ) {
                $last = $row;
            }
        }

        return $last;
    }

    /**
     * A text deliverable of a conversation has two copies, the Library's document and the chat's: the one corrected
     * last gives its text to the other, for a person who may change the document. Each keeps its versions.
     *
     * @param array<string,mixed> $artifact the latest version handed over
     */
    public function inStep(array $artifact, UserEntity $by): void
    {
        $filed = $artifact['payload']['document_id'] ?? null;
        $filed = $filed === null ? null : $this->em->find(DocumentEntity::class, new Id($filed));
        $shown = $artifact['payload']['canvas_artifact_id'] ?? null;
        $shown = $shown === null ? null : $this->em->find(ArtifactEntity::class, new Id($shown));
        if (
            !$filed instanceof DocumentEntity || !$shown instanceof ArtifactEntity || $filed->isTrashed()
            || $filed->getSourceFile() !== null || $filed->getContent()->value === $shown->getContent()->value
        ) {
            return;
        }
        try {
            $this->access->canEdit($filed, $by);
        } catch (MissionException) {
            return;
        }
        $versions = iterator_to_array($shown->getVersions(), false);
        if ($filed->getEditorUpdatedAt() > end($versions)->getCreatedAt()) {
            $shown->setContent($filed->getContent());
        } else {
            $history = new EditorDocumentRevisionService($this->em);
            $history->record($filed, $by, 'before_canvas_update');
            $filed->setContent($shown->getContent());
            // The editor opens on its own copy first: without one, it opens on this text.
            $filed->setEditorValue(null);
            $history->record($filed, $by, 'canvas_update');
        }
        $this->em->flush();
    }

    private function provider(array $mission): Provider\SessionProviderInterface
    {
        $claude = \AgentWork\Domain\Provider::mission($mission) === \AgentWork\Domain\Provider::ANTHROPIC;
        if ($claude && !$this->providers) {
            throw new MissionException('provider_adapter_unavailable');
        }

        return $this->providers?->forMission($mission)
            ?? new \AgentWork\Infrastructure\OpenAi\SessionProvider($this->client);
    }

    /**
     * A deliverable is one document, however many times it is corrected: the new version takes the place of the text
     * and of the file before, which stay in the document's history.
     */
    private function handOver(
        array $mission,
        array $row,
        string $name,
        FileEntity $file,
        string $sha256,
        ?string $text,
        ?WorkFolderEntity $folder,
    ): array {
        [$workspace, $owner] = $this->access->identities($mission, false);
        $provenance = self::provenance($this->store, $mission, $row, $name);
        $previous = $provenance['previous_artifact_id'] === null
            ? null
            : $this->store->get($provenance['previous_artifact_id'], $mission['workspace_id']);
        $history = new EditorDocumentRevisionService($this->em);
        $document = $this->documentBefore($mission, $previous, $folder, $name);
        if ($document !== null) {
            $history->record($document, $owner, 'agent');
            // An editor open on it learns that the text changed, and opens next on the new one.
            $page = $document->getEditorValue();
            $document->setEditorValue(
                $page === null || $text === null ? null : (new EditorDocumentFormatter())->rewritten($page, $text),
            );
        }
        $document ??= new DocumentEntity(
            $workspace,
            $owner,
            new Model($mission['payload']['configuration']['model']),
            new Title(self::titleOf($name)),
        );
        $document->setContent(new Content($text ?? DocumentEntity::DELIVERABLE . $name));
        $document->attachFile($file);
        $document->addMeta('agent_mission_id', $mission['id']);
        (new ChatCreationFiler($this->em))->fileIn($folder, $document, $owner);
        $this->em->persist($file);
        $this->em->persist($document);
        $history->record($document, $owner, 'agent');
        $this->em->flush();
        $row['payload'] = $provenance + [
            'document_id' => (string) $document->getId(),
            'file_id' => (string) $file->getId(),
            'object_key' => $file->getObjectKey()->value,
            'sha256' => $sha256,
            'size_bytes' => $file->getSize()->value,
            'url' => '/api/library/documents/' . $document->getId() . '/files/' . $file->getId() . '/content',
            'editable' => $text !== null,
        ] + $row['payload'] + ['path' => $name];
        // The chat reads this passage, so that the conversation goes on about the deliverable itself.
        $excerpt = $text ?? $this->wordsOf($name, $file, $owner->getLanguage()->value);
        if ($excerpt !== '') {
            $row['payload']['excerpt'] = mb_substr($excerpt, 0, 6000);
        }
        if ($text !== null) {
            $row['payload'] += $this->canvasDocument($mission, $row, $name, $text, $provenance);
        }
        $row['status'] = 'done';

        return $this->store->save($row);
    }

    /**
     * The first words of a file (Word, PDF, Excel, slides, web page…), '' when they cannot be read:
     * the file itself is what counts.
     */
    private function wordsOf(string $name, FileEntity $file, ?string $locale): string
    {
        $format = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($this->reader === null || $file->getSize()->value > 5 * 1024 * 1024) {
            return '';
        }

        return $this->reader->words($this->storage->read($file->getObjectKey()->value), $format, 6000, $locale);
    }

    /**
     * The document a new version goes into: the one of the version before, while it is the work owner's to change,
     * else the deliverable an Agent already filed under that name in the project (essai 15/12: one item, not two).
     */
    private function documentBefore(
        array $mission,
        ?array $previous,
        ?WorkFolderEntity $folder,
        string $name,
    ): ?DocumentEntity {
        $id = $previous['payload']['document_id'] ?? null;
        $document = $id === null ? null : $this->em->find(DocumentEntity::class, new Id($id));
        $root = $this->folder($mission);
        $filed = $document?->getWorkFolder();
        if (
            $document instanceof DocumentEntity && !$document->isTrashed()
            && ((string) $document->getUser()->getId() === $mission['owner_id']
                || ($filed !== null && in_array($filed, [$folder, $root], true)))
        ) {
            return $document;
        }

        return $this->sameDeliverable($folder, $name) ?? $this->sameDeliverable($root, $name);
    }

    /**
     * Une image, une vidéo ou un son écrit par l'Agent, rangé dans la Bibliothèque comme une
     * prise de ce travail : le Studio, le sélecteur du chat et les générations le reprennent.
     * Le type se lit dans les octets ; autre chose rend null.
     */
    public function take(
        array $mission,
        string $name,
        string $bytes,
        ?WorkFolderEntity $folder = null,
    ): ?AbstractLibraryItemEntity {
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
        (new ChatCreationFiler($this->em))->fileIn($folder ?? $this->folder($mission), $take, $owner);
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
        // Until 24/12 a document was filed with dashes instead of its spaces.
        $names = array_values(array_unique([$name, str_replace(' ', '-', $name), self::titleOf($name)]));
        $named = $this->em->getRepository(DocumentEntity::class)
            ->findBy(['workFolder' => $folder, 'title.value' => $names], ['createdAt' => 'DESC'], 5);
        foreach ($named as $doc) {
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
                (new ChatCreationFiler($this->em))->fileIn($folder, $doc, $owner);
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
            $name = self::nameOf($name, 'document');
            $sha256 = hash('sha256', $bytes);
            $folder = $this->subfolder($mission, $this->folder($mission), $subfolder);
            // Handed over again as it is: the same version. A former wording taken back is a new one.
            $latest = self::latest($this->store, $mission, $name);
            if (($latest['payload']['sha256'] ?? null) === $sha256) {
                return $latest;
            }
            $row = $this->store->create('artifact', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':render:' . $key, [], $mission['id']);
            if ($row['status'] === 'done') { return $row; }
            $path = 'missions/' . $mission['workspace_id'] . '/' . $row['id'] . '/' . self::objectName($name, 'document');
            $this->storage->write($path, $bytes);
            $file = new FileEntity(
                new Storage(PrivateStorageInterface::LOOKUP_KEY),
                new ObjectKey($path),
                new Url(),
                new Size(strlen($bytes)),
            );
            $editable = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['md', 'txt'], true)
                && mb_check_encoding($bytes, 'UTF-8') && !str_contains($bytes, "\0");

            return $this->handOver($mission, $row, $name, $file, $sha256, $editable ? $bytes : null, $folder);
        });
    }
}
