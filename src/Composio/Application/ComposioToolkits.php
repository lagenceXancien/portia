<?php

declare(strict_types=1);

namespace Composio\Application;

use Easy\Container\Attributes\Inject;

/**
 * Which Composio toolkits this installation offers.
 *
 * Composio publishes hundreds of them; only the ones an operator has opened
 * are ever shown or connectable. The per-toolkit administration screen writes
 * this option; until it exists the map is set directly and stays empty, which
 * means Composio is off — the safe default.
 *
 * The `mode` recorded here (`read` / `write`) is read by the tool layer later.
 * Connecting an account only asks whether the toolkit is open at all.
 */
final class ComposioToolkits
{
    private const MODE_OFF = 'off';

    /** @param null|array<string,mixed> $toolkits */
    public function __construct(
        #[Inject('option.composio.toolkits')]
        private ?array $toolkits = null,
    ) {
    }

    /** @return list<string> */
    public function available(): array
    {
        $slugs = [];

        foreach ($this->toolkits ?? [] as $slug => $configuration) {
            $slug = $this->normalize((string) $slug);

            if ($slug !== null && $this->mode($configuration) !== self::MODE_OFF) {
                $slugs[] = $slug;
            }
        }

        sort($slugs);

        return $slugs;
    }

    /**
     * The open toolkits, the most recently opened first. The settings screen
     * writes the map back in the order rows were opened, so its end is the
     * newest; available() sorts, this does not.
     *
     * @return list<string>
     */
    public function newestFirst(): array
    {
        $open = array_flip($this->available());
        $slugs = [];
        foreach (array_keys($this->toolkits ?? []) as $slug) {
            $slug = $this->normalize((string) $slug);
            if ($slug !== null && isset($open[$slug])) {
                $slugs[$slug] = true;
            }
        }

        return array_reverse(array_keys($slugs));
    }

    public function isAvailable(string $slug): bool
    {
        return in_array($this->normalize($slug), $this->available(), true);
    }

    /**
     * The Composio auth configuration this toolkit connects through.
     *
     * Composio identifies what is being authorized by a configuration, not by
     * a toolkit slug: it holds the OAuth application, whether Composio's own
     * or the operator's. Without one, no authorization can be opened at all,
     * which is why a toolkit missing it is shown as not yet configured rather
     * than offered with a button that fails.
     */
    public function authConfig(string $slug): ?string
    {
        $slug = $this->normalize($slug);

        foreach ($this->toolkits ?? [] as $key => $configuration) {
            if ($this->normalize((string) $key) !== $slug) {
                continue;
            }

            $id = is_array($configuration) ? ($configuration['auth_config_id'] ?? null) : null;

            return is_string($id) && trim($id) !== '' ? trim($id) : null;
        }

        return null;
    }

    /**
     * Whether actions that change something on the other side may be offered.
     *
     * Only an explicit `write` opens them. Reading is the default for an open
     * toolkit, because sending an e-mail is not the kind of thing an operator
     * should enable without meaning to.
     */
    public function allowsWriting(string $slug): bool
    {
        $slug = $this->normalize($slug);

        if ($slug === null || !$this->isAvailable($slug)) {
            return false;
        }

        foreach ($this->toolkits ?? [] as $key => $configuration) {
            if ($this->normalize((string) $key) === $slug) {
                return $this->mode($configuration) === 'write';
            }
        }

        return false;
    }

    /** The logo stored when the toolkit was opened from the catalogue, if any. */
    public function logo(string $slug): ?string
    {
        $logo = $this->stored($slug, 'logo');
        return $logo !== null && str_starts_with($logo, 'https://logos.composio.dev/') ? $logo : null;
    }

    /** The description stored from the catalogue, if any. */
    public function description(string $slug): ?string
    {
        $description = $this->stored($slug, 'description');
        return $description === null ? null : mb_substr($description, 0, 240);
    }

    /** The category stored from the catalogue, if any. */
    public function category(string $slug): ?string
    {
        $category = $this->stored($slug, 'category');
        return $category === null ? null : mb_substr($category, 0, 60);
    }

    /**
     * Whether the catalogue already told us enough to show this toolkit —
     * then nobody has to ask Composio for its description again, a call per
     * toolkit that a thousand open toolkits would turn into a slow page.
     */
    public function isDescribed(string $slug): bool
    {
        return $this->stored($slug, 'name') !== null && $this->logo($slug) !== null && $this->stored($slug, 'description') !== null;
    }

    private function stored(string $slug, string $field): ?string
    {
        $configuration = $this->toolkits[$this->normalize($slug) ?? ''] ?? null;
        $value = is_array($configuration) ? ($configuration[$field] ?? null) : null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** A readable name, derived rather than maintained as a second list. */
    public function label(string $slug): string
    {
        // The name Composio gave it, kept when it was opened from the catalogue.
        $configuration = $this->toolkits[$this->normalize($slug) ?? ''] ?? null;
        $name = is_array($configuration) ? ($configuration['name'] ?? null) : null;
        if (is_string($name) && trim($name) !== '') {
            return mb_substr(trim($name), 0, 80);
        }

        $slug = $this->normalize($slug) ?? $slug;

        return ucwords(str_replace(['_', '-'], ' ', $slug));
    }

    private function mode(mixed $configuration): string
    {
        if (is_string($configuration)) {
            return strtolower(trim($configuration));
        }

        if (is_array($configuration) && is_string($configuration['mode'] ?? null)) {
            return strtolower(trim($configuration['mode']));
        }

        // A toolkit listed without a mode is not implicitly open.
        return self::MODE_OFF;
    }

    private function normalize(string $slug): ?string
    {
        $slug = strtolower(trim($slug));

        return preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug) === 1
            ? $slug
            : null;
    }
}
