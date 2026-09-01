<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\ValueObjects\ContentFormat;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\ValueObjects\DeliveryMode;
use Publication\Domain\ValueObjects\PostType;

class PublicationPostEditor
{
    public function __construct(
        private PublicationMarkdownRenderer $markdown,
        private PublicationSlugger $slugger,
        private PublicationPostRepositoryInterface $posts,
    ) {
    }

    public function apply(PublicationPostEntity $post, array $payload): PublicationPostEntity
    {
        $title = trim((string) ($payload['title'] ?? ''));
        $markdown = trim((string) ($payload['body_markdown'] ?? ''));
        $excerpt = trim((string) ($payload['excerpt'] ?? ''));
        $seoDescription = trim((string) ($payload['seo_description'] ?? ''));
        $html = $this->markdown->toHtml($markdown);
        $text = $this->markdown->toText($markdown);

        $post->setTitle($title);
        $post->setSubtitle($payload['subtitle'] ?? null);
        $post->setExcerpt($excerpt !== '' ? $excerpt : $this->truncate($text, 180));
        $post->setBody($markdown, $html, $text);
        $post->setBodyJson(null);
        $post->setContentFormat(ContentFormat::MARKDOWN);
        $post->setEmailSubject($payload['email_subject'] ?? $title);
        $post->setEmailPreheader($payload['email_preheader'] ?? null);
        $post->setSeoTitle($payload['seo_title'] ?? $title);
        $post->setSeoDescription($seoDescription !== '' ? $seoDescription : $this->truncate($text, 160));
        $post->setPostType($this->resolveType($payload['post_type'] ?? null));
        $post->setDeliveryMode($this->resolveDeliveryMode($payload['delivery_mode'] ?? null));
        $post->setSlug($this->makeUniqueSlug($post, (string) ($payload['slug'] ?? ''), $title));

        if (array_key_exists('cover_image_url', $payload)) {
            $post->setCoverImageUrl($payload['cover_image_url'] ?? null);
        }

        if (array_key_exists('cover_image_path', $payload)) {
            $path = trim((string) ($payload['cover_image_path'] ?? ''));
            $post->setCoverImagePath($path !== '' ? $path : null);

            if ($path !== '') {
                $post->setCoverImageUrl(null);
            }
        }

        return $post;
    }

    private function resolveType(?string $value): PostType
    {
        return match ($value) {
            PostType::TUTORIAL->value => PostType::TUTORIAL,
            PostType::NEWS->value => PostType::NEWS,
            default => PostType::ARTICLE,
        };
    }

    private function resolveDeliveryMode(?string $value): DeliveryMode
    {
        return $value === DeliveryMode::WEB_EMAIL->value
            ? DeliveryMode::WEB_EMAIL
            : DeliveryMode::WEB;
    }

    private function makeUniqueSlug(PublicationPostEntity $post, string $slugInput, string $fallback): string
    {
        $base = $this->slugger->slugify($slugInput !== '' ? $slugInput : $fallback);
        $slug = $base;
        $index = 2;

        while (true) {
            try {
                $existing = $this->posts->bySlug($slug);

                if ($existing->getId()->equals($post->getId())) {
                    return $slug;
                }

                $slug = $base . '-' . $index;
                $index++;
            } catch (\RuntimeException) {
                return $slug;
            }
        }
    }

    private function truncate(string $value, int $maxLength): string
    {
        $value = trim($value);
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        return rtrim(mb_substr($value, 0, max(1, $maxLength - 3))) . '...';
    }
}
