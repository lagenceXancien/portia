<?php
declare(strict_types=1);
namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use Ai\Domain\Entities\{ArtifactEntity, DocumentEntity};
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Dataset\Domain\Entities\FileUnitEntity;
use File\Infrastructure\FileService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** A selection stays attached to its original source and its current access rules. */
final class MissionExcerpts
{
    public function __construct(private MissionAccess $access, private FileService $files, private DocumentReader $reader) {}

    public function preview(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $this->access->member($workspace, $user);
        $source = $input['source'] ?? [];
        if (!is_array($source)) { throw new MissionException('unsupported_source', 422); }
        $entity = $this->access->sources([$source], $workspace, $user)[0];
        $text = $this->text($entity);
        $hash = hash('sha256', $text);
        $parts = $input['parts'] ?? [['offset' => $input['offset'] ?? 0, 'length' => $input['length'] ?? 10000]];
        if (!is_array($parts) || $parts === [] || count($parts) > 20) { throw new MissionException('excerpt_parts_invalid', 422); }
        $ranges = []; $selected = []; $characters = 0;
        foreach ($parts as $part) {
            if (!is_array($part)) { throw new MissionException('excerpt_range_invalid', 422); }
            $selection = $this->selection($text, $part); $characters += mb_strlen($selection);
            if ($characters > 50000) { throw new MissionException('excerpt_parts_too_large', 422); }
            $ranges[] = ['offset' => $part['offset'] ?? 0, 'length' => $part['length'] ?? 10000, 'sha256' => $hash];
            $selected[] = $selection;
        }
        $result = ['text' => implode("\n\n[…]\n\n", $selected), 'total_characters' => mb_strlen($text), 'excerpts' => $ranges];
        // One-range clients remain compatible while the UI migrates to `excerpts`.
        if (count($ranges) === 1) { $result['excerpt'] = $ranges[0]; }
        return $result;
    }

    public function content(object $entity, array $excerpt): string
    {
        $text = $this->text($entity);
        $parts = isset($excerpt['parts']) ? $excerpt['parts'] : (array_is_list($excerpt) ? $excerpt : [$excerpt]);
        if (!is_array($parts) || $parts === [] || count($parts) > 20) { throw new MissionException('excerpt_parts_invalid', 422); }
        $selected = []; $characters = 0; $hash = hash('sha256', $text);
        foreach ($parts as $part) {
            if (!is_array($part) || !is_string($part['sha256'] ?? null) || !hash_equals($hash, $part['sha256'])) {
                throw new MissionException('excerpt_source_changed', 409);
            }
            $selection = $this->selection($text, $part); $characters += mb_strlen($selection);
            if ($characters > 50000) { throw new MissionException('excerpt_parts_too_large', 422); }
            $selected[] = $selection;
        }
        return implode("\n\n[…]\n\n", $selected);
    }

    public function sourceContent(object $entity, array $source): ?string
    {
        $selection = $source['excerpts'] ?? $source['excerpt'] ?? null;
        if ($selection === null) { return null; }
        if (!is_array($selection)) { throw new MissionException('invalid_excerpt', 422); }
        return $this->content($entity, $selection);
    }

    public function hasSelections(array $mission): bool
    {
        foreach ($mission['payload']['sources'] ?? [] as $source) {
            if (is_array($source) && (isset($source['excerpt']) || isset($source['excerpts']))) { return true; }
        }
        return false;
    }

    /** Safe local context for broad retrieval tools while an excerpt scope exists. */
    public function selectedContext(array $mission): array
    {
        [$workspace, $user] = $this->access->identities($mission);
        $entities = $this->access->sources($mission['payload']['sources'] ?? [], $workspace, $user);
        $blocks = [];
        foreach ($entities as $index => $entity) {
            $source = $mission['payload']['sources'][$index];
            $content = $this->sourceContent($entity, $source);
            if ($content === null) { continue; }
            $blocks[] = ['content' => $content, 'metadata' => [
                'source_index' => $index, 'source_type' => $source['type'] ?? null,
                'source_id' => $source['id'] ?? null, 'scope' => 'confirmed_excerpts_only',
            ]];
        }
        return $blocks;
    }

    private function selection(string $text, array $range): string
    {
        $offset = $range['offset'] ?? 0; $length = $range['length'] ?? 10000;
        if (!is_int($offset) || !is_int($length) || $offset < 0 || $offset >= mb_strlen($text) || $length < 1 || $length > 50000) {
            throw new MissionException('excerpt_range_invalid', 422);
        }
        return mb_substr($text, $offset, $length);
    }

    /**
     * Le texte d'une source, quelle que soit sa forme.
     *
     * Un document de bibliothèque et une pièce de la base de connaissances d'un
     * assistant sont le même objet pour qui veut les lire : un fichier, ou du
     * texte déjà écrit. Ils passent donc par le même lecteur, avec les mêmes
     * bornes de taille et d'encodage.
     */
    public function plainText(object $entity, int $max): string
    {
        return mb_substr($this->text($entity), 0, $max);
    }

    private function text(object $entity): string
    {
        if ($entity instanceof FileUnitEntity) {
            return $this->fromFile($entity->getFile());
        }

        if ((!$entity instanceof DocumentEntity && !$entity instanceof ArtifactEntity)
            || ($entity instanceof DocumentEntity && str_starts_with((string) $entity->getMeta('agent_input_mime'), 'image/'))) {
            throw new MissionException('excerpt_format_unsupported', 422);
        }
        $file = $entity instanceof DocumentEntity ? $entity->getAttachment() : null;
        if (!$file) { $text = (string) $entity->getContent()->value; }
        else { $text = $this->fromFile($file); }
        if (!is_string($text) || trim($text) === '' || !mb_check_encoding($text, 'UTF-8')) { throw new MissionException('excerpt_format_unsupported', 422); }
        if (strlen($text) > 50 * 1024 * 1024) { throw new MissionException('excerpt_file_too_large', 422); }
        return $text;
    }

    /** Bound both the declared size and bytes actually read before invoking existing parsers. */
    private function fromFile(\File\Domain\Entities\FileEntity $file): string
    {
        if ($file->getSize()->value > 50 * 1024 * 1024) { throw new MissionException('excerpt_file_too_large', 422); }
        $stream = $this->files->getFileStream($file);
        try { $bytes = stream_get_contents($stream, 50 * 1024 * 1024 + 1); }
        finally { fclose($stream); }
        if ($bytes === false || strlen($bytes) > 50 * 1024 * 1024) { throw new MissionException('excerpt_file_too_large', 422); }
        $extension = strtolower(pathinfo($file->getObjectKey()->value, PATHINFO_EXTENSION));
        $text = in_array($extension, ['txt', 'md'], true) ? $bytes : $this->reader->read($bytes, $extension);
        if (!is_string($text) || trim($text) === '' || !mb_check_encoding($text, 'UTF-8')) { throw new MissionException('excerpt_format_unsupported', 422); }

        return $text;
    }
}
