<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use League\CommonMark\CommonMarkConverter;

class PublicationMarkdownRenderer
{
    private CommonMarkConverter $converter;

    public function __construct()
    {
        $this->converter = new CommonMarkConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    public function toHtml(?string $markdown): string
    {
        $markdown = trim((string) $markdown);
        if ($markdown === '') {
            return '';
        }

        return (string) $this->converter->convert($markdown);
    }

    public function toText(?string $markdown): string
    {
        $html = $this->toHtml($markdown);
        $text = trim(html_entity_decode(strip_tags($html)));
        $text = preg_replace("/\r\n|\r/", "\n", $text);
        $text = preg_replace("/\n{3,}/", "\n\n", (string) $text);
        return trim((string) $text);
    }
}
