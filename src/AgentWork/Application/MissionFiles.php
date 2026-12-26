<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use Ai\Domain\Entities\DocumentEntity;
use Composio\Infrastructure\Http\ComposioCatalog;
use File\Infrastructure\FileService;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\RequestFactoryInterface;
use Shared\Infrastructure\FileSystem\ObjectStorage\StoredFileUrlSigner;
use Shared\Infrastructure\Http\GuardedClientInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Files between Portia and the applications an Agent works with (verrou 7, 08/12). Three ways, none written for one
 * application: a document of Portia sent into a file field of a Composio action; a short-lived link to a document,
 * for whatever takes a link (an MCP server, an upload by address); a file at a link kept in the work's folder.
 * Every document is opened as the person who launched the work may open it.
 */
final class MissionFiles
{
    /** Big enough for a deck or a scanned contract, small enough to hold in memory. */
    public const MAX_BYTES = 50 * 1024 * 1024;
    public const LINK_SECONDS = 3600;
    public const LINK_PREFIX = 'agent-files/';

    public function __construct(
        private MissionAccess $access,
        private FileService $files,
        private StoredFileUrlSigner $signer,
        private CanonicalPublicUrl $publicUrl,
        private ?GuardedClientInterface $http = null,
        private ?RequestFactoryInterface $requests = null,
    ) {
    }

    /**
     * A document of Portia, as the person may read it: its name, type and bytes. A written document without a
     * file goes as its text.
     *
     * @return array{name:string,mimetype:string,bytes:string,file_id:?string}
     */
    public function document(string $documentId, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $document = $this->access->sources([['type' => 'library_item', 'id' => $documentId]], $workspace, $user)[0] ?? null;
        if (!$document instanceof DocumentEntity) {
            throw new MissionException('portia_document_not_found', 404, 'Aucun document de Portia lisible avec cet id. Reprends l\'id dans la liste des documents du dossier.');
        }
        $title = trim((string) $document->getTitle()->value) ?: 'document';
        foreach ($document->getFiles() as $file) {
            if ((int) $file->getSize()->value > self::MAX_BYTES) {
                throw new MissionException('portia_document_too_big', 422, 'Ce fichier dépasse 50 Mo : il ne part pas par ici.');
            }
            // The text of an Agent's deliverable as it stands today, the person's corrections included.
            $bytes = $document->getSourceFile() === null
                ? (string) $document->getContent()->value
                : $this->files->getFileContents($file);
            $name = pathinfo($title, PATHINFO_EXTENSION) !== '' ? $title : $title . '.' . ($file->getExtension() ?: 'bin');

            return ['name' => self::safeName($name), 'mimetype' => self::mimetype($bytes, $name), 'bytes' => $bytes, 'file_id' => (string) $file->getId()];
        }
        $name = pathinfo($title, PATHINFO_EXTENSION) !== '' ? $title : $title . '.md';

        return ['name' => self::safeName($name), 'mimetype' => 'text/markdown', 'bytes' => (string) $document->getContent()->value, 'file_id' => null];
    }

    /**
     * The arguments of a Composio action, each `{"portia_document_id": …}` replaced by the file Composio holds.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    public function forComposio(array $arguments, ComposioCatalog $catalog, string $toolkit, string $slug, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $walk = function (mixed $value) use (&$walk, $catalog, $toolkit, $slug, $workspace, $user): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (is_string($value[ComposioCatalog::PORTIA_FILE] ?? null)) {
                $file = self::shareable($this->document($value[ComposioCatalog::PORTIA_FILE], $workspace, $user));

                return $catalog->upload($toolkit, $slug, $file['name'], $file['mimetype'], $file['bytes']);
            }

            return array_map($walk, $value);
        };

        return $walk($arguments);
    }

    /**
     * What leaves for an application (recette 08/12): a document written in Portia goes as a PDF, not as the
     * « devis.md » a client cannot open. A real file goes as it is.
     *
     * @param array{name:string,mimetype:string,bytes:string,file_id:?string} $file
     * @return array{name:string,mimetype:string,bytes:string,file_id:?string}
     */
    public static function shareable(array $file): array
    {
        // A text file the Agent deposited (« devis.md », recette 08/12) is text too.
        if ($file['file_id'] !== null && preg_match('/\.(md|markdown|txt)$/i', $file['name']) !== 1) {
            return $file;
        }
        $name = (string) preg_replace('/\.(md|markdown|txt)$/i', '', $file['name']);
        $text = ltrim($file['bytes']);
        // The text's own first heading is the PDF's title, printed once.
        $title = str_replace(['-', '_'], ' ', $name);
        if (preg_match('/^#\s+(.+)\R?/u', $text, $head) === 1) {
            [$title, $text] = [trim($head[1]), substr($text, strlen($head[0]))];
        }

        return ['name' => $name . '.pdf', 'mimetype' => 'application/pdf',
            'bytes' => (new \Shared\Infrastructure\Pdf\SimplePdfGenerator())->generate($title, $text), 'file_id' => $file['file_id']];
    }

    /** A link anyone holding it may open for an hour, to a document the person may read. */
    public function link(string $documentId, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $file = $this->document($documentId, $workspace, $user);
        if ($file['file_id'] === null) {
            throw new MissionException('portia_document_has_no_file', 422, 'Ce document est un texte écrit dans Portia, sans fichier : passe son texte plutôt qu\'un lien.');
        }
        $path = self::LINK_PREFIX . $documentId . '/' . $file['file_id'];
        $url = $this->publicUrl->forPath('/' . $path) . '?' . $this->signer->query($path, self::LINK_SECONDS);

        return ['url' => $url, 'name' => $file['name'], 'mimetype' => $file['mimetype'], 'expires_in_seconds' => self::LINK_SECONDS];
    }

    /** Whether a link given by `link()` is still good. */
    public function accepts(string $documentId, string $fileId, array $query): bool
    {
        return $this->signer->accepts(self::LINK_PREFIX . $documentId . '/' . $fileId, $query);
    }

    /**
     * The file at a link an application gave (an attachment, an export), fetched over https.
     *
     * @return array{name:string,bytes:string}
     */
    public function fetch(string $url, string $name): array
    {
        if ($this->http === null || $this->requests === null) {
            throw new MissionException('file_fetch_unavailable', 503);
        }
        if (!str_starts_with($url, 'https://')) {
            throw new MissionException('file_link_refused', 422, 'Seule une adresse en https:// est acceptée.');
        }
        try {
            $response = $this->http->withHttpsOnly()->withMaxBytes(self::MAX_BYTES)->withMaxDuration(120.0)
                ->sendRequest($this->requests->createRequest('GET', $url));
        } catch (\Psr\Http\Client\ClientExceptionInterface $error) {
            throw new MissionException('file_link_unreachable', 422, 'Le fichier n\'a pas pu être téléchargé à cette adresse (' . $error->getMessage() . ').');
        }
        if ($response->getStatusCode() !== 200) {
            throw new MissionException('file_link_unreachable', 422, 'L\'adresse a répondu ' . $response->getStatusCode() . ' : pas de fichier.');
        }
        $name = trim($name) !== '' ? $name : (basename((string) parse_url($url, PHP_URL_PATH)) ?: 'fichier');

        return ['name' => self::safeName($name), 'bytes' => (string) $response->getBody()];
    }

    private static function mimetype(string $bytes, string $name): string
    {
        $found = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return $found !== '' && $found !== 'application/octet-stream' ? $found : match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'md' => 'text/markdown', 'txt' => 'text/plain', 'csv' => 'text/csv',
            default => 'application/octet-stream',
        };
    }

    private static function safeName(string $name): string
    {
        return mb_substr(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '-', $name) ?: 'fichier', 0, 150);
    }
}
