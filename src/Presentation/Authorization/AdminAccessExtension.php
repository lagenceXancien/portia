<?php

declare(strict_types=1);

namespace Presentation\Authorization;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * admin_can(), admin_can_open() and admin_can_write() for the templates of
 * the admin (custom admin roles, lot 2). The extension holds no service: it
 * reads the AdminAccess the view middleware puts in the page, so the console
 * can build Twig without a request or a user (a service in the constructor
 * once broke `bin/console migrations` at deploy time).
 */
final class AdminAccessExtension extends AbstractExtension
{
    /** @return list<TwigFunction> */
    public function getFunctions(): array
    {
        $context = ['needs_context' => true];

        return [
            new TwigFunction('admin_can', $this->can(...), $context),
            new TwigFunction('admin_can_open', $this->canOpen(...), $context),
            new TwigFunction('admin_can_write', $this->canWrite(...), $context),
        ];
    }

    /** @param array<string, mixed> $context */
    public function can(array $context, string $key): bool
    {
        $access = $context['admin_access'] ?? null;

        return $access instanceof AdminAccess && $access->can($key);
    }

    /** @param array<string, mixed> $context */
    public function canOpen(array $context, string $url): bool
    {
        $access = $context['admin_access'] ?? null;

        return $access instanceof AdminAccess && $access->canOpen($url);
    }

    /**
     * Whether the role may write on a page: the current one by default.
     *
     * @param array<string, mixed> $context
     */
    public function canWrite(array $context, ?string $url = null): bool
    {
        $access = $context['admin_access'] ?? null;
        $url ??= $context['admin_path'] ?? null;

        return $access instanceof AdminAccess && is_string($url) && $access->canWrite($url);
    }
}
