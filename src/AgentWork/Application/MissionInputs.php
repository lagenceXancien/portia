<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use Ai\Domain\Entities\{ArtifactEntity, DocumentEntity};
use File\Infrastructure\FileService;
final class MissionInputs
{
    public function __construct(private MissionAccess $access, private FileService $files,
        private \AgentWork\Infrastructure\Persistence\MissionStore $store, private \AgentWork\Infrastructure\OpenAi\AgentsClient $client,
        private ?MissionExcerpts $excerpts = null, private ?Provider\ProviderRegistry $providers = null) {}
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
                if (!in_array($environment['type'] ?? '', ['openai_hosted', 'anthropic_hosted', 'anthropic_self_hosted'], true)) { throw new MissionException('file_environment_required', 422); }
                $inline += strlen($this->excerpt($source, $excerpt));
                if ($inline > 10 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
                continue;
            }
            $file = $this->file($source);
            if ($this->isImage($source)) {
                // Un Agent qui génère se sert d'une photo par son identifiant, même s'il ne peut pas la voir :
                // une photo de référence en haute définition dépasse vite ce qu'un modèle accepte de voir.
                if ($this->generates($mission) && !$this->visible($mission, $source)) { continue; }
                if (($mission['payload']['configuration']['profile']['capabilities']['images'] ?? false) !== true) { throw new MissionException('image_input_not_qualified', 422); }
                if (!$file || $file->getSize()->value > 750000) { throw new MissionException('image_requires_smaller_version', 422); }
                $bytes = $this->files->getFileContents($file);
                if (strlen($bytes) > 750000 || !in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) { throw new MissionException('invalid_image_input', 422); }
                continue;
            }
            if ($file && !in_array($environment['type'] ?? '', ['openai_hosted', 'anthropic_hosted', 'anthropic_self_hosted'], true)) { throw new MissionException('file_environment_required', 422); }
            if (!$file && ($source instanceof DocumentEntity || $source instanceof ArtifactEntity)) {
                $size = strlen((string) $source->getContent()->value); $inline += $size;
                if ($size > 5 * 1024 * 1024 || $inline > 10 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
            } elseif ($file && $file->getSize()->value <= 5 * 1024 * 1024 && $inline + $file->getSize()->value <= 10 * 1024 * 1024) { $inline += $file->getSize()->value; }
            if ($file && $file->getSize()->value > 50 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
            if ($source instanceof \Ai\Domain\Entities\ImageEntity && ($mission['payload']['configuration']['profile']['capabilities']['images'] ?? false) !== true) { throw new MissionException('image_input_not_qualified', 422); }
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
        if (($mission['payload']['configuration']['profile']['capabilities']['images'] ?? false) !== true) { return false; }
        $file = $this->file($source);
        if (!$file || $file->getSize()->value > 750000) { return false; }
        $bytes = $this->files->getFileContents($file);
        return strlen($bytes) <= 750000 && in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true);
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
        // Une Routine qui tient une page à jour (e18) : le résultat va dans la page, pas dans un livrable.
        if (MissionTools::pageOf($mission) !== null && MissionTools::routineOf($mission) !== null) {
            $parts[] = ['type' => 'input_text', 'text' => 'Ce travail tient à jour une page de la personne. Lis-la avec ' . MissionTools::PAGE_READ
                . ', puis ajoute-y ce qui est nouveau avec ' . MissionTools::PAGE_WRITE . ' : une section datée du jour, à la suite, sans réécrire le reste. '
                . 'Pas de livrable à déposer en plus. S’il n’y a rien de nouveau, n’écris rien et dis-le en une phrase.'];
        } elseif (MissionTools::pageOf($mission) !== null) {
            // Asked from a page's chat (e24): the Agent said « placed at the end of the page » after only depositing a deliverable.
            $parts[] = ['type' => 'input_text', 'text' => 'La personne a demandé ce travail depuis une de ses pages. Tu peux la lire avec ' . MissionTools::PAGE_READ
                . '. Ce que la demande dit d’y mettre (un film, une image, un son, un texte), pose-le avec ' . MissionTools::PAGE_WRITE
                . ', un média par son take_id : un livrable déposé n’est pas dans la page. Ne dis pas qu’une chose est dans la page sans l’y avoir posée.'];
        }
        // Une reprise ouvre une session neuve : l'Agent ne retrouvait plus les prises qu'il avait déjà
        // créées et proposait de tout refaire (recette 26/09). On les lui redonne, prêtes à monter.
        if ($this->generates($mission) && ($mission['payload']['attempt_number'] ?? 1) > 1 && ($made = $this->madeTakes($mission)) !== []) {
            $parts[] = ['type' => 'input_text', 'text' => "Créations déjà terminées dans ce travail, à reprendre par leur take_id (mount_takes, images, frames, media, deposit_deliverable) sans les regénérer :\n" . implode("\n", $made)];
        }
        foreach ($sources as $source) {
            if (!$this->isImage($source) || ($this->generates($mission) && !$this->visible($mission, $source))) { continue; }
            $file = $this->file($source); $bytes = $this->files->getFileContents($file);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true) || strlen($bytes) > 750000) { throw new MissionException('image_requires_smaller_version', 422); }
            $parts[] = ['type' => 'input_image', 'image_url' => 'data:' . $mime . ';base64,' . base64_encode($bytes)];
        }
        return $parts;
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
            $source instanceof DocumentEntity => $source->getAttachment(),
            $source instanceof \Dataset\Domain\Entities\FileUnitEntity => $source->getFile(),
            $source instanceof \Ai\Domain\Entities\ImageEntity => $source->getOutputFile(),
            default => null,
        };
    }
    public function files(array $mission, bool $local = false): array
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
            $excerpt = $mission['payload']['sources'][$index]['excerpts'] ?? $mission['payload']['sources'][$index]['excerpt'] ?? null;
            if ($excerpt !== null) {
                $content = $this->excerpt($source, $excerpt); $total += strlen($content);
                if ($total > 10 * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
                $result[] = ['type' => 'inline', 'path' => '/workspace/inputs/' . $index . '-extrait.txt', 'data' => base64_encode($content)];
                continue;
            }
            if ($this->isImage($source)) { continue; }
            if (self::readOnDemand($mission['payload']['sources'][$index] ?? [])) { continue; }
            $file = $this->file($source);
            if (!$file && !$source instanceof DocumentEntity && !$source instanceof ArtifactEntity) { continue; }
            $name = $file ? basename($file->getObjectKey()->value) : 'document.txt';
            $name = substr(preg_replace('/[^A-Za-z0-9._-]/', '_', $name), -120);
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
                    $result[] = ['type' => 'file_id', 'path' => '/workspace/inputs/' . $index . '-' . $name, 'file_id' => $upload['payload']['file_id']];
                } finally { fclose($stream); }
                continue;
            }
            $content = $file ? $this->files->getFileContents($file) : (string) $source->getContent()->value;
            $size = strlen($content); $total += $size;
            if ($size > ($local ? 50 : 5) * 1024 * 1024 || $total > ($local ? 200 : 10) * 1024 * 1024) { throw new MissionException('input_requires_extraction_or_batches', 422); }
            $result[] = ['type' => 'inline', 'path' => '/workspace/inputs/' . $index . '-' . $name, 'data' => base64_encode($content)];
        }
        return $result;
    }
    private function excerpt(object $source, mixed $excerpt): string
    {
        if (!$this->excerpts || !is_array($excerpt)) { throw new MissionException('invalid_excerpt', 422); }
        return $this->excerpts->content($source, $excerpt);
    }
}
