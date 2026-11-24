<?php

declare(strict_types=1);

namespace ClientPresentation\Application\Services;

final class ClientPresentationRenderer
{
    public function __construct(
        /** The product's name set in Settings › General, shown when the folder has no branding (r05). */
        #[\Easy\Container\Attributes\Inject('option.site.name')]
        private mixed $siteName = null,
    ) {}

    /**
     * @return array<int,array<string,mixed>>
     */
    public function blocks(array $content): array
    {
        $blocks = is_array($content['blocks'] ?? null) ? $content['blocks'] : [];

        // An empty line or heading (a template's hint not written in) is not shown.
        return array_values(array_filter($blocks, static fn (mixed $block): bool => is_array($block) && !(
            in_array($block['type'] ?? null, ['paragraph', 'header'], true)
            && trim(strip_tags((string) ($block['data']['text'] ?? ''))) === ''
        )));
    }

    public function plainText(array $content): string
    {
        $parts = [];

        foreach ($this->blocks($content) as $block) {
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $type = (string) ($block['type'] ?? '');

            $parts[] = match ($type) {
                'header' => strip_tags((string) ($data['text'] ?? '')),
                'quote' => strip_tags((string) ($data['text'] ?? '')),
                'avataworkAsset' => trim((string) ($data['title'] ?? '') . "\n" . (string) ($data['caption'] ?? '')),
                default => strip_tags((string) ($data['text'] ?? '')),
            };
        }

        return trim(implode("\n\n", array_filter($parts)));
    }

    /**
     * A presentation opens on its title heading: it is the export's title,
     * not a second one under it.
     *
     * @return array{0:string,1:array<int,array<string,mixed>>}
     */
    private function titleAndBody(string $title, array $content): array
    {
        $blocks = $this->blocks($content);
        $first = $blocks[0] ?? null;

        if (($first['type'] ?? null) === 'header' && (int) ($first['data']['level'] ?? 0) === 1) {
            $heading = html_entity_decode(strip_tags((string) $first['data']['text']), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return [trim($heading), array_slice($blocks, 1)];
        }

        return [$title, $blocks];
    }

    public function exportMarkdown(string $title, array $content): string
    {
        [$title, $blocks] = $this->titleAndBody($title, $content);
        $parts = ['# ' . trim($title)];

        foreach ($blocks as $block) {
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $type = (string) ($block['type'] ?? '');

            if ($type === 'header') {
                $level = min(3, max(1, (int) ($data['level'] ?? 2)));
                $parts[] = str_repeat('#', $level) . ' ' . trim(strip_tags((string) ($data['text'] ?? '')));
                continue;
            }

            if ($type === 'list') {
                $items = is_array($data['items'] ?? null) ? $data['items'] : [];
                $parts[] = implode("\n", array_map(
                    static fn ($item): string => '- ' . trim(strip_tags((string) (
                        is_array($item) ? ($item['content'] ?? '') : $item
                    ))),
                    $items
                ));
                continue;
            }

            if ($type === 'quote') {
                $parts[] = '> ' . trim(strip_tags((string) ($data['text'] ?? '')));
                continue;
            }

            if ($type === 'avataworkAsset') {
                $asset = trim((string) ($data['title'] ?? 'Asset'));
                $caption = trim(strip_tags((string) ($data['caption'] ?? '')));
                $parts[] = '## ' . $asset . ($caption !== '' ? "\n\n" . $caption : '');
                continue;
            }

            $parts[] = trim(strip_tags((string) ($data['text'] ?? '')));
        }

        return trim(implode("\n\n", array_filter($parts)));
    }

    public function exportHtml(string $title, array $content, array $options = []): string
    {
        $brandingTitle = trim((string) ($options['branding_title'] ?? ''));
        $brandingNote = trim((string) ($options['branding_note'] ?? ''));
        [$title, $blocks] = $this->titleAndBody($title, $content);
        $body = implode("\n", array_map(
            fn (array $block): string => $this->blockHtml($block),
            $blocks
        ));
        $safeTitle = $this->escape($title);
        $brand = $brandingTitle !== ''
            ? '<div class="brand">' . $this->escape($brandingTitle) . '</div>'
            : '<div class="brand">' . $this->escape(is_string($this->siteName) && trim($this->siteName) !== '' ? trim($this->siteName) : 'Avatawork') . '</div>';
        $note = $brandingNote !== ''
            ? '<p class="muted">' . nl2br($this->escape($brandingNote)) . '</p>'
            : '';
        $styles = implode('', [
            'body{font-family:Inter,Arial,sans-serif;margin:0;background:#f7f7f8;color:#1f2328}',
            '.wrap{max-width:880px;margin:0 auto;padding:48px 24px}',
            '.brand{color:#69707d;font-size:13px;font-weight:700;text-transform:uppercase}',
            '.card{background:white;border:1px solid #e4e7ec;border-radius:8px;padding:32px;',
            'box-shadow:0 14px 40px rgba(15,23,42,.07)}',
            'h1{font-size:36px;line-height:1.1;margin:8px 0 18px}',
            'h2{font-size:24px;margin:32px 0 12px}',
            'p,li{font-size:16px;line-height:1.65}',
            '.asset{overflow:hidden;border:1px solid #e4e7ec;border-radius:8px;',
            'margin:24px 0;background:#fbfbfc}',
            '.asset-media{background:#f1f3f5}',
            '.asset img,.asset video{display:block;width:100%;max-height:520px;',
            'object-fit:contain;background:#f8fafc}',
            '.asset audio{display:block;width:100%;padding:18px;box-sizing:border-box}',
            '.asset-body{padding:18px}',
            '.asset-type{font-size:12px;color:#69707d;text-transform:uppercase;',
            'font-weight:700;letter-spacing:0}',
            '.asset h2{margin:6px 0 0;font-size:20px}',
            '.asset.attachment{box-shadow:none}',
            '.asset.attachment .asset-media{padding:16px}',
            '.asset.attachment .asset-media a{color:#1f2328;font-weight:600}',
            '.muted{color:#69707d}',
        ]);

        return '<!doctype html>'
            . '<html lang="fr"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $safeTitle . '</title>'
            . '<style>' . $styles . '</style>'
            . '</head><body><main class="wrap"><section class="card">'
            . $brand
            . '<h1>' . $safeTitle . '</h1>'
            . $note
            . $body
            . '</section></main></body></html>';
    }

    private function blockHtml(array $block): string
    {
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $type = (string) ($block['type'] ?? '');

        if ($type === 'header') {
            $level = min(3, max(1, (int) ($data['level'] ?? 2)));
            return '<h' . $level . '>' . $this->inlineHtml((string) ($data['text'] ?? '')) . '</h' . $level . '>';
        }

        if ($type === 'list') {
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $tag = ($data['style'] ?? '') === 'ordered' ? 'ol' : 'ul';
            $html = '';
            foreach ($items as $item) {
                $content = is_array($item) ? ($item['content'] ?? '') : $item;
                $html .= '<li>' . $this->inlineHtml((string) $content) . '</li>';
            }
            return '<' . $tag . '>' . $html . '</' . $tag . '>';
        }

        if ($type === 'quote') {
            return '<blockquote>' . $this->inlineHtml((string) ($data['text'] ?? '')) . '</blockquote>';
        }

        if ($type === 'avataworkAsset') {
            $mode = in_array(($data['presentation_mode'] ?? null), ['media', 'attachment'], true)
                ? (string) $data['presentation_mode']
                : (in_array(($data['asset_type'] ?? null), ['image', 'video', 'audio'], true)
                    ? 'media'
                    : 'attachment');
            $url = trim((string) (
                ($data['preview_url'] ?? '')
                ?: ($data['thumbnail_url'] ?? '')
                ?: ($data['download_url'] ?? '')
            ));
            $media = '';
            if ($url !== '' && $mode === 'attachment') {
                $media = '<p><a href="' . $this->escape($url) . '">' . $this->escape(__('Open attachment')) . '</a></p>';
            } elseif ($url !== '' && ($data['asset_type'] ?? '') === 'image') {
                $media = '<img src="' . $this->escape($url) . '" alt="">';
            } elseif ($url !== '' && ($data['asset_type'] ?? '') === 'video') {
                $media = '<video src="' . $this->escape($url) . '" controls></video>';
            } elseif ($url !== '' && ($data['asset_type'] ?? '') === 'audio') {
                $media = '<audio src="' . $this->escape($url) . '" controls></audio>';
            } elseif ($url !== '') {
                $media = '<p><a href="' . $this->escape($url) . '">' . $this->escape(__('Open asset')) . '</a></p>';
            }

            return '<article class="asset ' . $mode . '">'
                . ($media !== '' ? '<div class="asset-media">' . $media . '</div>' : '')
                . '<div class="asset-body">'
                . '<div class="asset-type">' . $this->escape((string) ($data['asset_type'] ?? 'asset')) . '</div>'
                . '<h2>' . $this->escape((string) ($data['title'] ?? 'Asset')) . '</h2>'
                . '<p class="muted">' . nl2br($this->escape((string) ($data['caption'] ?? ''))) . '</p>'
                . '</div>'
                . '</article>';
        }

        return '<p>' . $this->inlineHtml((string) ($data['text'] ?? '')) . '</p>';
    }

    private function inlineHtml(string $value): string
    {
        return preg_replace(
            [
                '/&lt;(\/?(?:b|strong|i|em|u|mark|code))&gt;/',
                '/&lt;br\s*\/?&gt;/',
            ],
            [
                '<$1>',
                '<br>',
            ],
            $this->escapeText($value)
        ) ?? $this->escapeText($value);
    }

    /** Stored text is HTML: an entity already written (« l&#039;offre ») stays one, not « &amp;#039; » (22/11). */
    private function escapeText(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
