<?php

declare(strict_types=1);

namespace ClientPresentation\Application\Services;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Presentation\Resources\Api\ClientPresentationResource;

final class ClientPresentationPublicAccess
{
    private const ASSET_KINDS = ['preview', 'thumbnail', 'download'];
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', 'lvh.me', 'avatawork.localhost'];
    private const PRIVATE_REFERENCE_KEYS = [
        'workspace_id', 'work_folder_id', 'folder_id', 'user_id', 'owner_id',
        'resource_id', 'source_id', 'assistant_id', 'preset_id', 'voice_id',
        'library_item_id', 'conversation_id', 'client_presentation_id',
        'file_id', 'cover_file_id', 'asset_id', 'internal_url', 'internal_href',
    ];

    public function resource(ClientPresentationEntity $presentation, array $comments = []): array
    {
        $resource = (new ClientPresentationResource($presentation, $comments))->jsonSerialize();
        $resource['content'] = $this->publicContent($presentation);
        $resource['comments'] = array_map(
            fn (array $comment): array => $this->publicComment($comment),
            array_filter($resource['comments'] ?? [], 'is_array')
        );

        unset(
            $resource['metadata'],
            $resource['analytics'],
            $resource['history'],
            $resource['recipients'],
            $resource['workspace_id'],
            $resource['user_id'],
            $resource['folder'],
            $resource['access']
        );

        return $resource;
    }

    public function publicContent(ClientPresentationEntity $presentation): array
    {
        $content = $presentation->getContent();
        $blocks = is_array($content['blocks'] ?? null) ? $content['blocks'] : [];
        $content['blocks'] = array_values(array_map(
            fn (array $block): array => $this->sanitizeProjection(
                $this->publicBlock($presentation, $block),
            ),
            array_filter($blocks, 'is_array')
        ));

        /** @var array $projection */
        $projection = $this->sanitizeProjection($content);

        return $projection;
    }

    public function publicBlock(ClientPresentationEntity $presentation, array $block): array
    {
        if (($block['type'] ?? null) !== 'avataworkAsset') {
            return $block;
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $data = $this->sanitizeAssetData($data);
        $blockId = $this->blockId($block);

        foreach (self::ASSET_KINDS as $kind) {
            $url = $this->signedAssetUrl($presentation, $data, $blockId, $kind);
            if ($kind === 'download') {
                $data['download_url'] = $url;
                continue;
            }

            $data[$kind . '_url'] = $url;
        }

        $block['data'] = $data;
        return $block;
    }

    public function assetBlock(ClientPresentationEntity $presentation, string $blockId): ?array
    {
        foreach (($presentation->getContent()['blocks'] ?? []) as $block) {
            if (!is_array($block)) {
                continue;
            }

            if (($block['type'] ?? null) !== 'avataworkAsset') {
                continue;
            }

            if ($this->blockId($block) === $blockId) {
                return $block;
            }
        }

        return null;
    }

    public function knownBlockIds(ClientPresentationEntity $presentation): array
    {
        $ids = [];
        foreach (($presentation->getContent()['blocks'] ?? []) as $block) {
            if (is_array($block)) {
                $id = $this->blockId($block);
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    public function validateCommentTarget(
        ClientPresentationEntity $presentation,
        ?string $blockId,
        ?string $assetId,
        ?string $assetType
    ): array {
        $blockId = trim((string) $blockId);
        if ($blockId === '') {
            return [null, null, null];
        }

        $block = $this->assetBlock($presentation, $blockId);
        if (!$block) {
            return [null, null, null];
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $expectedAssetId = trim((string) ($data['asset_id'] ?? ''));
        $expectedAssetType = trim((string) ($data['asset_type'] ?? ''));

        if ($assetId !== null && trim($assetId) !== '' && trim($assetId) !== $expectedAssetId) {
            return [null, null, null];
        }

        if ($assetType !== null && trim($assetType) !== '' && trim($assetType) !== $expectedAssetType) {
            return [null, null, null];
        }

        return [
            $blockId,
            $expectedAssetType !== '' ? $expectedAssetType : null,
            $expectedAssetId !== '' ? $expectedAssetId : null,
        ];
    }

    public function fileIdForKind(array $assetData, string $kind): ?string
    {
        if (!in_array($kind, self::ASSET_KINDS, true)) {
            return null;
        }

        $fileId = match ($kind) {
            'thumbnail' => (string) (($assetData['cover_file_id'] ?? '') ?: ($assetData['file_id'] ?? '')),
            default => (string) ($assetData['file_id'] ?? ''),
        };

        $fileId = trim($fileId);
        return $fileId === '' ? null : $fileId;
    }

    /**
     * Le lien d'un fichier expire, et il tombe dès que le mot de passe de la
     * présentation change : un lien transmis ne vaut plus pour toujours sans
     * le mot de passe (audit C2-33).
     */
    public function signature(ClientPresentationEntity $presentation, string $blockId, string $kind, string $fileId, int $expires): string
    {
        return hash_hmac(
            'sha256',
            implode('|', [
                (string) $presentation->getPublicToken(),
                $blockId,
                $kind,
                $fileId,
                (string) $expires,
                hash('sha256', (string) ($presentation->getMetadata()['share']['password_hash'] ?? '')),
            ]),
            (string) env('JWT_TOKEN')
        );
    }

    public function signatureMatches(
        ClientPresentationEntity $presentation,
        string $blockId,
        string $kind,
        string $fileId,
        string $signature,
        int $expires,
    ): bool {
        return $expires >= time() && hash_equals(
            $this->signature($presentation, $blockId, $kind, $fileId, $expires),
            $signature
        );
    }

    public function isPublicRemoteUrl(?string $url): bool
    {
        $url = trim((string) $url);
        if ($url === '') {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $scheme === 'https'
            && $host !== ''
            && !in_array($host, self::LOCAL_HOSTS, true)
            && !str_ends_with($host, '.localhost')
            && !str_ends_with($host, '.lvh.me');
    }

    public function blockId(array $block): string
    {
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        return trim((string) (($data['block_id'] ?? '') ?: ($block['id'] ?? '')));
    }

    private function sanitizeAssetData(array $data): array
    {
        foreach (['preview_url', 'thumbnail_url', 'download_url'] as $key) {
            unset($data[$key]);
        }

        $snapshot = is_array($data['snapshot'] ?? null) ? $data['snapshot'] : [];
        if (isset($snapshot['metadata']) && is_array($snapshot['metadata'])) {
            unset(
                $snapshot['metadata']['preview_url'],
                $snapshot['metadata']['thumbnail_url'],
                $snapshot['metadata']['download_url'],
                $snapshot['metadata']['href']
            );
        }
        $data['snapshot'] = $snapshot;

        return $data;
    }

    public function publicComment(array $comment): array
    {
        unset($comment['author_email'], $comment['author_user_id']);
        return $comment;
    }

    private function sanitizeProjection(mixed $value): mixed
    {
        if (is_array($value)) {
            $sanitized = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && in_array(strtolower($key), self::PRIVATE_REFERENCE_KEYS, true)) {
                    continue;
                }
                $sanitized[$key] = $this->sanitizeProjection($item);
            }
            return $sanitized;
        }
        if (
            is_string($value)
            && (str_starts_with($value, '/app/') || str_starts_with($value, '/api/'))
        ) {
            return null;
        }

        return $value;
    }

    private function signedAssetUrl(ClientPresentationEntity $presentation, array $data, string $blockId, string $kind): ?string
    {
        if (!$presentation->getPublicToken() || $blockId === '') {
            return null;
        }

        $fileId = $this->fileIdForKind($data, $kind);
        if (!$fileId) {
            return null;
        }

        // Valable 24 h, arrondi à l'heure pour que le navigateur garde le fichier en cache.
        $expires = (intdiv(time(), 3600) + 25) * 3600;

        return sprintf(
            '/p/%s/assets/%s/%s?e=%d&s=%s',
            rawurlencode((string) $presentation->getPublicToken()),
            rawurlencode($blockId),
            rawurlencode($kind),
            $expires,
            rawurlencode($this->signature($presentation, $blockId, $kind, $fileId, $expires))
        );
    }
}
