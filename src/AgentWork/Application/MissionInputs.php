<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use Ai\Application\Services\Context\ConversationTranscript;
use Ai\Domain\Entities\{ArtifactEntity, ConversationEntity, DocumentEntity};
use Ai\Domain\ValueObjects\ArtifactFormat;
use File\Infrastructure\FileService;
use Shared\Infrastructure\Uploads\Picture;
final class MissionInputs
{
    /** The heaviest picture a model is shown, in bytes; a heavier one is shown smaller. */
    private const PICTURE = 750000;
    /** Where a work has files of its own. */
    public const HOSTED = ['openai_hosted', 'anthropic_hosted', 'anthropic_self_hosted'];
    private const PICTURES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    /** @var \WeakMap<object,?string> pictures as they are shown, by file: opening a large one takes a while */
    private \WeakMap $looks;

    public function __construct(
        private MissionAccess $access,
        private FileService $files,
        private \AgentWork\Infrastructure\Persistence\MissionStore $store,
        private \AgentWork\Infrastructure\OpenAi\AgentsClient $client,
        private ?MissionExcerpts $excerpts = null,
        private ?Provider\ProviderRegistry $providers = null,
        private ?ConversationTranscript $transcript = null,
    ) {
        $this->looks = new \WeakMap();
    }
    public function validate(array $mission): void
    {
        [$workspace, $owner] = $this->access->identities($mission);
        $entities = $this->access->sources($mission['payload']['sources'], $workspace, $owner);
        $environment = $mission['payload']['configuration']['profile']['environment'] ?? ['type' => 'none'];
        $environmentFiles = $environment['files'] ?? [];
        if (!is_array($environmentFiles) || count($entities) + count($environmentFiles) > 50) { throw new MissionException('too_many_input_files', 422); }
        $inline = 0;
        foreach ($environmentFiles as $entry) {
            if (($entry['type'] ?? '') !== 'inline') { continue; }
            $bytes = base64_decode($entry['data'] ?? '', true);
            if ($bytes === false || strlen($bytes) > 5 * 1024 * 1024) { throw new MissionException('invalid_inline_file', 422); }
            $inline += strlen($bytes);
        }
        if ($inline > 10 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
        foreach ($entities as $index => $source) {
            // Une pièce de la base de connaissances ne monte jamais chez le
            // fournisseur : l'agent l'ouvre avec `read_document`, qui la lit
            // ici. Exiger un environnement de fichiers hébergé pour elle
            // rendait toute demande impossible dès que l'assistant avait une
            // base, sur la capacité même que ce produit publie.
            if (self::readOnDemand($mission['payload']['sources'][$index] ?? [])) { continue; }
            $excerpt = $mission['payload']['sources'][$index]['excerpts'] ?? $mission['payload']['sources'][$index]['excerpt'] ?? null;
            if ($excerpt !== null) {
                self::assertHosted($environment);
                $inline += strlen($this->excerpt($source, $excerpt));
                if ($inline > 10 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
                continue;
            }
            $file = $this->file($source);
            if ($this->isImage($source)) {
                // Un Agent qui génère se sert d'une photo par son identifiant, même s'il ne peut pas la voir.
                if ($this->generates($mission) && !$this->visible($mission, $source)) { continue; }
                if (($mission['payload']['configuration']['profile']['capabilities']['images'] ?? false) !== true) { throw new MissionException('image_input_not_qualified', 422); }
                if ($this->look($source) === null) {
                    $isBig = $file && $file->getSize()->value > self::PICTURE;
                    throw new MissionException($isBig ? 'image_requires_smaller_version' : 'invalid_image_input', 422);
                }
                continue;
            }
            if ($file) {
                self::assertHosted($environment);
            }
            if (!$file && ($source instanceof DocumentEntity || $source instanceof ArtifactEntity)) {
                $size = strlen((string) $source->getContent()->value); $inline += $size;
                if ($size > 5 * 1024 * 1024 || $inline > 10 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
            } elseif ($file && $file->getSize()->value <= 5 * 1024 * 1024 && $inline + $file->getSize()->value <= 10 * 1024 * 1024) { $inline += $file->getSize()->value; }
            if ($file && $file->getSize()->value > 50 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
            if ($source instanceof \Ai\Domain\Entities\ImageEntity && ($mission['payload']['configuration']['profile']['capabilities']['images'] ?? false) !== true) { throw new MissionException('image_input_not_qualified', 422); }
        }
    }
    /** A file is only given where the Agent has a computer to open it on. */
    private static function assertHosted(array $environment): void
    {
        if (!in_array($environment['type'] ?? '', self::HOSTED, true)) {
            throw new MissionException('file_environment_required', 422);
        }
    }
    /** Ce que l'agent lit sur demande, au lieu de le recevoir en pièce jointe. */
    private static function readOnDemand(array $source): bool
    {
        return ($source['type'] ?? '') === 'data_unit';
    }
    /** Un Agent qui génère des images ou des vidéos. */
    private function generates(array $mission): bool
    {
        return array_intersect(['generate_image', 'generate_video'], $mission['payload']['configuration']['tools'] ?? []) !== [];
    }
    /** Une image que le modèle de l'Agent peut recevoir pour la voir. */
    private function visible(array $mission, object $source): bool
    {
        return ($mission['payload']['configuration']['profile']['capabilities']['images'] ?? false) === true
            && $this->look($source) !== null;
    }
    /** The picture as the model is shown it: itself, or a lighter copy; null when it is none it can look at. */
    private function look(object $source): ?string
    {
        $file = $this->file($source);
        if (!$file) {
            return null;
        }
        if (!$this->looks->offsetExists($file)) {
            $bytes = $this->files->getFileContents($file);
            $look = strlen($bytes) > self::PICTURE ? Picture::lighter($bytes, self::PICTURE) : $bytes;
            $this->looks[$file] = in_array(self::kind($bytes), self::PICTURES, true) ? $look : null;
        }

        return $this->looks[$file];
    }
    private static function kind(string $bytes): string
    {
        return (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    }
    private function isImage(object $source): bool
    {
        return $source instanceof \Ai\Domain\Entities\ImageEntity || ($source instanceof DocumentEntity && str_starts_with((string) $source->getMeta('agent_input_mime'), 'image/'));
    }
    public function messageContent(array $mission, string $text): array
    {
        $this->access->audience($mission); $this->validate($mission);
        [$workspace, $owner] = $this->access->identities($mission);
        $parts = [['type' => 'input_text', 'text' => $text]];
        $sources = $this->access->sources($mission['payload']['sources'], $workspace, $owner);
        // L'Agent qui génère doit pouvoir désigner ce qu'on lui a confié : son identifiant, pas seulement ses pixels.
        $given = [];
        foreach ($sources as $source) {
            if (!$source instanceof \Ai\Domain\Entities\AbstractLibraryItemEntity || !$this->generates($mission)) { continue; }
            $type = $source instanceof DocumentEntity ? (string) ($source->getMeta('agent_input_mime') ?: 'document') : match (true) {
                $source instanceof \Ai\Domain\Entities\ImageEntity => 'image', $source instanceof \Ai\Domain\Entities\VideoEntity => 'video',
                $source instanceof \Ai\Domain\Entities\SpeechEntity, $source instanceof \Ai\Domain\Entities\CompositionEntity => 'audio', default => 'document' };
            $given[] = '- « ' . $source->getTitle()->value . ' » (' . $type . ($this->isImage($source) && !$this->visible($mission, $source) ? ', non affichée ici' : '') . ') : ' . $source->getId();
        }
        if ($given !== []) { $parts[] = ['type' => 'input_text', 'text' => "Fichiers confiés par la personne, à passer par leur identifiant dans images, frames ou media :\n" . implode("\n", $given)]; }
        foreach (array_filter([self::pageRules($mission), $this->takesMade($mission)]) as $rules) {
            $parts[] = ['type' => 'input_text', 'text' => $rules];
        }
        foreach ($this->images($mission) as $image) {
            $parts[] = ['type' => 'input_image', 'image_url' => $image];
        }
        return $parts;
    }

    /** What the Agent does with the page the work is tied to; nothing when there is none. */
    public static function pageRules(array $mission): string
    {
        if (MissionTools::pageOf($mission) === null) {
            return '';
        }
        // Une Routine qui tient une page à jour (e18) : le résultat va dans la page, pas dans un livrable.
        if (MissionTools::routineOf($mission) !== null) {
            return 'Ce travail tient à jour une page de la personne. Lis-la avec ' . MissionTools::PAGE_READ
                . ', puis ajoute-y ce qui est nouveau avec ' . MissionTools::PAGE_WRITE
                . ' : une section datée du jour, à la suite, sans réécrire le reste. Pas de livrable à déposer en '
                . 'plus. S’il n’y a rien de nouveau, n’écris rien et dis-le en une phrase.';
        }

        // Asked from a page's chat (e24): the Agent said « placed at the end of the page »
        // after only depositing a deliverable.
        return 'La personne a demandé ce travail depuis une de ses pages. Tu peux la lire avec '
            . MissionTools::PAGE_READ . '. Ce que la demande dit d’y mettre (un film, une image, un son, un texte), '
            . 'pose-le avec ' . MissionTools::PAGE_WRITE
            . ', un média par son take_id : un livrable déposé n’est pas dans la page. '
            . 'Ne dis pas qu’une chose est dans la page sans l’y avoir posée.';
    }

    /**
     * Une reprise ouvre une session neuve : l'Agent ne retrouvait plus les prises qu'il avait déjà
     * créées et proposait de tout refaire (recette 26/09). On les lui redonne, prêtes à monter.
     */
    public function takesMade(array $mission): string
    {
        $made = $this->generates($mission) && ($mission['payload']['attempt_number'] ?? 1) > 1
            ? $this->madeTakes($mission) : [];

        return $made === [] ? '' : 'Créations déjà terminées dans ce travail, à reprendre par leur take_id '
            . "(mount_takes, images, frames, media, deposit_deliverable) sans les regénérer :\n" . implode("\n", $made);
    }

    /**
     * The images of the work the model looks at, by the id of their document.
     *
     * @param list<string>|null $only these ids; every one when null
     * @return array<string,string> data URLs
     */
    public function images(array $mission, ?array $only = null): array
    {
        [$workspace, $owner] = $this->access->identities($mission);
        $images = [];
        foreach ($this->access->sources($mission['payload']['sources'], $workspace, $owner) as $index => $source) {
            $key = (string) ($mission['payload']['sources'][$index]['id'] ?? $index);
            if (
                !$this->isImage($source) || ($only !== null && !in_array($key, $only, true))
                || ($this->generates($mission) && !$this->visible($mission, $source))
            ) {
                continue;
            }
            $bytes = $this->look($source) ?? throw new MissionException('image_requires_smaller_version', 422);
            $images[$key] = 'data:' . self::kind($bytes) . ';base64,' . base64_encode($bytes);
        }

        return $images;
    }

    /**
     * The work's documents as the Agent names them: their place in the list (the source_index of its tools),
     * their title, their id, and where each one is read.
     */
    public function listing(array $mission): string
    {
        [$workspace, $owner] = $this->access->identities($mission);
        $sources = $mission['payload']['sources'] ?? [];
        $lines = [];
        foreach ($this->access->sources($sources, $workspace, $owner) as $index => $entity) {
            $place = $this->placeOf($mission, $sources[$index], $entity);
            $lines[] = '[' . $index . '] « ' . self::titleOf($entity) . ' » ('
                . $this->kindOf($mission, $index, $entity) . ', id ' . $sources[$index]['id'] . ')'
                . ($place === null ? '' : ' : ' . $place);
        }
        if ($lines !== [] && $this->generates($mission)) {
            $lines[] = 'Une image, une vidéo ou un son de cette liste se passe par son id dans images, frames ou '
                . 'media.';
        }

        return implode("\n", $lines);
    }

    /** Where a source is in the Agent's terminal; null for one that is no file there. */
    public function placeOf(array $mission, array $source, object $entity): ?string
    {
        $name = $this->mountName($mission, $source, $entity);

        return $name === null ? null : '/mnt/session/uploads/' . $name;
    }

    public static function titleOf(object $entity): string
    {
        $title = match (true) {
            method_exists($entity, 'getTitle') => $entity->getTitle(),
            method_exists($entity, 'getName') => $entity->getName(),
            method_exists($entity, 'getDisplayPath') => $entity->getDisplayPath(),
            default => '',
        };

        return trim((string) (is_object($title) ? $title->value ?? '' : $title)) ?: 'sans titre';
    }

    /** What a source is, and how it is reached when it is no file. */
    private function kindOf(array $mission, int $index, object $entity): string
    {
        $source = $mission['payload']['sources'][$index];

        return match ($source['type']) {
            'work_folder' => 'dossier de travail',
            'assistant' => 'assistant, ses consignes sont dans ce contexte',
            'preset' => 'modèle de document',
            'rag_document', 'data_unit' => 'document de la base de connaissances, à lire par son source_index',
            'sharepoint_binding' => 'dossier SharePoint',
            default => match (true) {
                isset($source['excerpts']) || isset($source['excerpt']) => 'extrait choisi par la personne',
                $this->isImage($entity) => $this->generates($mission) && !$this->visible($mission, $entity)
                    ? 'image, non affichée ici' : 'image, montrée avec ce message',
                $entity instanceof \Ai\Domain\Entities\VideoEntity => 'vidéo',
                $entity instanceof \Ai\Domain\Entities\SpeechEntity,
                $entity instanceof \Ai\Domain\Entities\CompositionEntity => 'son',
                $entity instanceof ConversationEntity => 'conversation, tous ses messages mot pour mot',
                default => 'document',
            },
        };
    }

    /**
     * The file a source becomes in the sandbox, or null when it is no file. Named after its title and marked by its
     * content: a session that goes on from one work to the next mounts the same document once, a corrected one anew.
     */
    private function mountName(array $mission, array $source, object $entity): ?string
    {
        $excerpt = $source['excerpts'] ?? $source['excerpt'] ?? null;
        $environment = $mission['payload']['configuration']['profile']['environment']['type'] ?? '';
        // A picture is shown, and is a file too: to look closer, or to place it in a document. An Agent that
        // generates passes its pictures by their id.
        $shownOnly = $this->isImage($entity)
            && ($this->generates($mission) || !in_array($environment, self::HOSTED, true));
        if ($excerpt === null && ($shownOnly || self::readOnDemand($source))) {
            return null;
        }
        $file = $this->file($entity);
        $written = $entity instanceof DocumentEntity || $entity instanceof ArtifactEntity;
        // A conversation is mounted once, whatever is added to it: the session hears the rest as it is said.
        if ($excerpt === null && !$file && !$written && !$entity instanceof ConversationEntity) {
            return null;
        }
        $content = $file ? $file->getObjectKey()->value : ($written ? (string) $entity->getContent()->value : '');
        $title = $written ? MissionArtifacts::titleOf(self::titleOf($entity)) : self::titleOf($entity);
        // What the Library and the chat keep as a text is Markdown.
        $markdown = $entity instanceof ArtifactEntity ? $entity->getFormat() === ArtifactFormat::MARKDOWN : $written;
        $extension = match (true) {
            $file && $excerpt === null => strtolower(pathinfo($content, PATHINFO_EXTENSION)),
            $excerpt === null && $markdown => 'md',
            default => 'txt',
        };
        if (str_ends_with(strtolower($title), '.' . $extension)) {
            $title = substr($title, 0, -strlen($extension) - 1);
        }
        $title = transliterator_transliterate('Any-Latin; Latin-ASCII', $title) ?: $title;
        $title = trim(preg_replace('/[^A-Za-z0-9.-]+/', '_', $title), '_.') ?: 'document';
        $mark = substr(hash('sha256', (string) json_encode([$source['id'] ?? '', $excerpt, $content])), 0, 8);

        return substr($title, 0, 80) . '-' . $mark . ($extension === '' ? '' : '.' . $extension);
    }
    /** @return list<string> Les prises prêtes de ce travail, une ligne par prise : « titre » (type) : take_id. */
    private function madeTakes(array $mission): array
    {
        $types = ['generate_image' => 'image', 'generate_video' => 'vidéo', 'generate_voice' => 'voix off', 'generate_music' => 'musique', 'keep_output' => 'fichier gardé'];
        $lines = [];
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            $type = $types[$operation['payload']['name'] ?? ''] ?? null;
            if ($type === null || $operation['status'] !== 'done') { continue; }
            $output = json_decode((string) ($operation['payload']['result']['output'] ?? ''), true);
            $take = $operation['payload']['take'] ?? (is_array($output) ? $output : null);
            if (!is_array($take) || ($take['status'] ?? '') !== 'ready' || empty($take['take_id'])) { continue; }
            $arguments = $operation['payload']['arguments'] ?? [];
            $title = mb_substr(trim((string) ($arguments['title'] ?? $arguments['prompt'] ?? $arguments['text'] ?? '')), 0, 80);
            $lines[$operation['id']] = '- « ' . ($title !== '' ? $title : $type) . ' » (' . $type . ') : ' . $take['take_id'];
        }
        ksort($lines);
        return array_values($lines);
    }
    private function file(object $source): ?\File\Domain\Entities\FileEntity
    {
        return match (true) {
            $source instanceof DocumentEntity => $source->getSourceFile(),
            $source instanceof \Dataset\Domain\Entities\FileUnitEntity => $source->getFile(),
            $source instanceof \Ai\Domain\Entities\ImageEntity => $source->getOutputFile(),
            default => null,
        };
    }
    /**
     * The files to mount for this work.
     *
     * @param array<string,mixed> $mounted by name, those the session already has: they are not read again
     */
    public function files(array $mission, bool $local = false, array $mounted = []): array
    {
        if (\AgentWork\Domain\Provider::mission($mission) === \AgentWork\Domain\Provider::ANTHROPIC && !$this->providers) { throw new MissionException('provider_adapter_unavailable'); }
        $provider = $this->providers?->forMission($mission) ?? new \AgentWork\Infrastructure\OpenAi\SessionProvider($this->client);
        $this->access->audience($mission);
        $this->validate($mission);
        [$workspace, $owner] = $this->access->identities($mission);
        $result = []; $total = 0;
        foreach ($mission['payload']['configuration']['profile']['environment']['files'] ?? [] as $entry) {
            if (($entry['type'] ?? '') === 'inline') { $total += strlen(base64_decode($entry['data'], true)); }
        }
        foreach ($this->access->sources($mission['payload']['sources'], $workspace, $owner) as $index => $source) {
            $name = $this->mountName($mission, $mission['payload']['sources'][$index] ?? [], $source);
            if ($name === null || isset($mounted[$name])) {
                continue;
            }
            $mounted[$name] = true;
            $path = '/workspace/inputs/' . $name;
            $excerpt = $mission['payload']['sources'][$index]['excerpts'] ?? $mission['payload']['sources'][$index]['excerpt'] ?? null;
            if ($excerpt !== null) {
                $content = $this->excerpt($source, $excerpt); $total += strlen($content);
                if ($total > 10 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
                $result[] = ['type' => 'inline', 'path' => $path, 'data' => base64_encode($content)];
                continue;
            }
            $file = $this->file($source);
            if (!$local && $file && ($file->getSize()->value > 5 * 1024 * 1024 || $total + $file->getSize()->value > 10 * 1024 * 1024)) {
                $stream = $this->files->getFileStream($file);
                try {
                    $hash = hash_init('sha256'); hash_update_stream($hash, $stream); $sha = hash_final($hash); rewind($stream);
                    $upload = $this->store->create('provider_file', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $sha,
                        ['name' => 'avatawork-' . $mission['id'] . '-' . $sha . '-' . $name], $mission['id']);
                    if (empty($upload['payload']['file_id'])) {
                        if (($upload['payload']['started'] ?? false) === true) {
                            $matches = [];
                            foreach ($provider->uploadedFiles() as $candidate) { if (($candidate['filename'] ?? '') === $upload['payload']['name']) { $matches[] = $candidate; } }
                            if (count($matches) !== 1) {
                                $upload['status'] = 'reconciliation';
                                $upload['payload']['candidates'] = array_map(fn (array $candidate) => [
                                    'id' => isset($candidate['id']) ? $this->client->id((string) $candidate['id']) : null,
                                    'filename' => (string) ($candidate['filename'] ?? ''),
                                    'bytes' => is_numeric($candidate['bytes'] ?? null) ? (int) $candidate['bytes'] : null,
                                    'created_at' => $candidate['created_at'] ?? null,
                                ], $matches);
                                $upload['payload']['reconciliation_reason'] = $matches === [] ? 'no_candidate' : 'ambiguous_candidates';
                                $this->store->save($upload);
                                throw new MissionException('file_upload_requires_reconciliation');
                            }
                            $remote = $matches[0];
                        } else {
                            $upload['payload']['started'] = true; $upload = $this->store->save($upload);
                            $remote = $provider->upload($stream, $upload['payload']['name']);
                        }
                        $upload['payload']['file_id'] = $this->client->id($remote['id']); $upload['status'] = 'done'; $upload = $this->store->save($upload);
                    }
                    $result[] = ['type' => 'file_id', 'path' => $path, 'file_id' => $upload['payload']['file_id']];
                } finally { fclose($stream); }
                continue;
            }
            $content = match (true) {
                $file !== null => $this->files->getFileContents($file),
                $source instanceof ConversationEntity => $this->said($source),
                default => (string) $source->getContent()->value,
            };
            $size = strlen($content); $total += $size;
            if ($size > ($local ? 50 : 5) * 1024 * 1024 || $total > ($local ? 200 : 10) * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
            $result[] = ['type' => 'inline', 'path' => $path, 'data' => base64_encode($content)];
        }
        return $result;
    }
    /** A conversation, word for word; its latest part when it is longer than a work may carry. */
    private function said(ConversationEntity $conversation): string
    {
        $text = implode("\n\n---\n\n", $this->transcript?->said($conversation) ?? []);

        return mb_strcut($text, max(0, strlen($text) - 4 * 1024 * 1024));
    }
    private function excerpt(object $source, mixed $excerpt): string
    {
        if (!$this->excerpts || !is_array($excerpt)) { throw new MissionException('invalid_excerpt', 422); }
        return $this->excerpts->content($source, $excerpt);
    }
}
