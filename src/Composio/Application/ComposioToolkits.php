<?php

declare(strict_types=1);

namespace Composio\Application;

use Easy\Container\Attributes\Inject;
use Option\Application\OptionSecretPolicy;

/**
 * Which Composio toolkits this installation offers.
 *
 * Once a Composio API key is configured, every Composio toolkit is open by
 * default (`open_all = true`) without requiring an administrator to enable
 * them one by one. The per-toolkit map (`option.composio.toolkits`) then acts
 * as an override layer: an operator can still disable a specific toolkit
 * (`mode: off`), restrict it to `read`, or pin a custom OAuth `auth_config_id`.
 *
 * Switching `open_all` to `false` restores strict allowlist behavior.
 */
final class ComposioToolkits
{
    private const MODE_OFF = 'off';
    private const MODE_READ = 'read';
    private const MODE_WRITE = 'write';

    /** @param null|array<string,mixed> $toolkits */
    public function __construct(
        #[Inject('option.composio.toolkits')]
        private ?array $toolkits = null,
        #[Inject('option.composio.api_key')]
        private ?string $apiKey = null,
        #[Inject('option.composio.open_all')]
        private null|bool|int|string $openAll = null,
        #[Inject('option.composio.default_mode')]
        private ?string $defaultMode = null,
    ) {
    }

    /**
     * Whether every Composio toolkit is open automatically without per-toolkit
     * activation by an administrator.
     *
     * True by default as soon as a Composio API key is saved, unless the
     * operator explicitly opts into manual allowlist mode (`open_all = false`).
     */
    public function isOpenAll(): bool
    {
        if (!$this->hasApiKey()) {
            return false;
        }

        return $this->isOpenAllEnabled();
    }

    /**
     * The saved preference for automatic open-all mode, independent of whether
     * an API key has been pasted yet (used to initialize the admin toggle).
     */
    public function isOpenAllEnabled(): bool
    {
        if (is_bool($this->openAll)) {
            return $this->openAll;
        }

        if (is_int($this->openAll)) {
            return $this->openAll !== 0;
        }

        if (is_string($this->openAll)) {
            $normalized = strtolower(trim($this->openAll));
            if (in_array($normalized, ['0', 'false', 'off', 'no'], true)) {
                return false;
            }
            if (in_array($normalized, ['1', 'true', 'on', 'yes'], true)) {
                return true;
            }
        }

        return true;
    }

    /** Default access level for toolkits opened automatically (`write` or `read`). */
    public function defaultMode(): string
    {
        return strtolower(trim((string) $this->defaultMode)) === self::MODE_READ
            ? self::MODE_READ
            : self::MODE_WRITE;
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
        $slug = $this->normalize($slug);
        if ($slug === null) {
            return false;
        }

        $override = $this->overrideConfiguration($slug);
        if ($override !== null) {
            return $this->mode($override) !== self::MODE_OFF;
        }

        return $this->isOpenAll();
    }

    /**
     * The Composio auth configuration this toolkit connects through.
     *
     * Composio identifies what is being authorized by a configuration, not by
     * a toolkit slug: it holds the OAuth application, whether Composio's own
     * or the operator's. When `isOpenAll()` is active and no override is set,
     * `ComposioConnectionService::start()` resolves or creates a Composio
     * managed configuration on demand.
     */
    public function authConfig(string $slug): ?string
    {
        $slug = $this->normalize($slug);
        if ($slug === null) {
            return null;
        }

        $configuration = $this->overrideConfiguration($slug);
        $id = is_array($configuration) ? ($configuration['auth_config_id'] ?? null) : null;

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    /**
     * Whether actions that change something on the other side may be offered.
     *
     * An explicit per-toolkit override always wins. Otherwise, when all
     * toolkits are open automatically, this follows `defaultMode()` (still
     * gated by the workspace plan's `composio_write` right and per-action
     * user approval cards).
     */
    public function allowsWriting(string $slug): bool
    {
        $slug = $this->normalize($slug);

        if ($slug === null || !$this->isAvailable($slug)) {
            return false;
        }

        $override = $this->overrideConfiguration($slug);
        if ($override !== null) {
            return $this->mode($override) === self::MODE_WRITE;
        }

        return $this->isOpenAll() && $this->defaultMode() === self::MODE_WRITE;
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
        $normalized = $this->normalize($slug);
        if ($normalized === null) {
            return null;
        }

        $configuration = $this->overrideConfiguration($normalized);
        $value = is_array($configuration) ? ($configuration[$field] ?? null) : null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** A readable name, derived rather than maintained as a second list. */
    public function label(string $slug): string
    {
        // The name Composio gave it, kept when it was opened from the catalogue.
        $name = $this->stored($slug, 'name');
        if ($name !== null) {
            return mb_substr($name, 0, 80);
        }

        $slug = $this->normalize($slug) ?? $slug;

        return ucwords(str_replace(['_', '-'], ' ', $slug));
    }

    private function hasApiKey(): bool
    {
        $key = trim((string) $this->apiKey);
        if ($key === '' || $key === OptionSecretPolicy::SENTINEL) {
            return false;
        }

        if (preg_match('/^[A-Z][A-Z0-9_]*=(?<key>.*)$/', $key, $matches) === 1) {
            return trim($matches['key']) !== '';
        }

        return true;
    }

    private function overrideConfiguration(string $normalizedSlug): mixed
    {
        if ($this->toolkits === null) {
            return null;
        }

        if (array_key_exists($normalizedSlug, $this->toolkits)) {
            return $this->toolkits[$normalizedSlug];
        }

        foreach ($this->toolkits as $key => $configuration) {
            if ($this->normalize((string) $key) === $normalizedSlug) {
                return $configuration;
            }
        }

        return null;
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
