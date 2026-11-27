<?php

declare(strict_types=1);

namespace Presentation\Authorization;

use User\Domain\ValueObjects\AdminPermission;

/**
 * Which right a back-office URL asks for. One table, URL prefix to the pair
 * « view, manage » of its module: GET and HEAD ask for « view », the other
 * methods for « manage ». A few entries name a right directly: the
 * read-only POSTs (exports), the secret settings and the sensitive actions.
 * The most specific entry wins; an URL absent from the table is refused, so
 * a forgotten route closes instead of opening (custom admin roles, lot 1).
 */
final class AdminRoutePermissions
{
    private const READ_METHODS = ['GET', 'HEAD', 'OPTIONS'];
    private const ALL_METHODS = ['GET', 'HEAD', 'OPTIONS', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * URL prefix to [view, manage]. A trailing « $ » means the exact path
     * only; a « * » segment matches any single segment.
     *
     * @var array<string, array{AdminPermission, AdminPermission}>
     */
    private const MODULES = [
        '/admin$' => [AdminPermission::DASHBOARD_VIEW, AdminPermission::DASHBOARD_MANAGE],
        '/admin/dashboard$' => [AdminPermission::DASHBOARD_VIEW, AdminPermission::DASHBOARD_MANAGE],
        '/admin/analytics' => [AdminPermission::ANALYTICS_VIEW, AdminPermission::ANALYTICS_MANAGE],
        '/admin/api/reports' => [AdminPermission::ANALYTICS_VIEW, AdminPermission::ANALYTICS_MANAGE],
        '/admin/workspaces/*/logs/usage' => [AdminPermission::ANALYTICS_VIEW, AdminPermission::ANALYTICS_MANAGE],
        '/admin/api/workspaces/*/logs/usage' => [AdminPermission::ANALYTICS_VIEW, AdminPermission::ANALYTICS_MANAGE],
        '/admin/feedback' => [AdminPermission::FEEDBACK_VIEW, AdminPermission::FEEDBACK_MANAGE],
        '/admin/api/generation-feedback' => [AdminPermission::FEEDBACK_VIEW, AdminPermission::FEEDBACK_MANAGE],
        '/admin/categories' => [AdminPermission::CATALOG_VIEW, AdminPermission::CATALOG_MANAGE],
        '/admin/templates' => [AdminPermission::CATALOG_VIEW, AdminPermission::CATALOG_MANAGE],
        '/admin/presets' => [AdminPermission::CATALOG_VIEW, AdminPermission::CATALOG_MANAGE],
        '/admin/seeds' => [AdminPermission::CATALOG_VIEW, AdminPermission::CATALOG_MANAGE],
        '/admin/settings/seeds' => [AdminPermission::CATALOG_VIEW, AdminPermission::CATALOG_MANAGE],
        '/admin/api/categories' => [AdminPermission::CATALOG_VIEW, AdminPermission::CATALOG_MANAGE],
        '/admin/api/presets' => [AdminPermission::CATALOG_VIEW, AdminPermission::CATALOG_MANAGE],
        '/admin/api/seeds' => [AdminPermission::CATALOG_VIEW, AdminPermission::CATALOG_MANAGE],
        '/admin/assistants' => [AdminPermission::ASSISTANTS_VIEW, AdminPermission::ASSISTANTS_MANAGE],
        '/admin/api/assistants' => [AdminPermission::ASSISTANTS_VIEW, AdminPermission::ASSISTANTS_MANAGE],
        '/admin/api/coach' => [AdminPermission::ASSISTANTS_VIEW, AdminPermission::ASSISTANTS_MANAGE],
        '/admin/agents' => [AdminPermission::AGENTS_VIEW, AdminPermission::AGENTS_MANAGE],
        '/admin/routine-templates' => [AdminPermission::AGENTS_VIEW, AdminPermission::AGENTS_MANAGE],
        '/admin/settings/agents' => [AdminPermission::AGENTS_VIEW, AdminPermission::AGENTS_MANAGE],
        '/admin/settings/missions' => [AdminPermission::AGENTS_VIEW, AdminPermission::AGENTS_MANAGE],
        '/admin/api/agents' => [AdminPermission::AGENTS_VIEW, AdminPermission::AGENTS_MANAGE],
        '/admin/api/missions' => [AdminPermission::AGENTS_VIEW, AdminPermission::AGENTS_MANAGE],
        '/admin/api/routine-templates' => [AdminPermission::AGENTS_VIEW, AdminPermission::AGENTS_MANAGE],
        '/admin/connectors' => [AdminPermission::CONNECTORS_VIEW, AdminPermission::CONNECTORS_MANAGE],
        '/admin/api/connectors' => [AdminPermission::CONNECTORS_VIEW, AdminPermission::CONNECTORS_MANAGE],
        '/admin/api/composio' => [AdminPermission::CONNECTORS_VIEW, AdminPermission::CONNECTORS_MANAGE],
        '/admin/voices' => [AdminPermission::VOICES_VIEW, AdminPermission::VOICES_MANAGE],
        '/admin/api/voices' => [AdminPermission::VOICES_VIEW, AdminPermission::VOICES_MANAGE],
        '/admin/api/models' => [AdminPermission::MODELS_VIEW, AdminPermission::MODELS_MANAGE],
        '/admin/api/provider-alerts' => [AdminPermission::MODELS_VIEW, AdminPermission::MODELS_MANAGE],
        '/admin/api/watch' => [AdminPermission::MODELS_VIEW, AdminPermission::MODELS_MANAGE],
        '/admin/plans' => [AdminPermission::PLANS_VIEW, AdminPermission::PLANS_MANAGE],
        '/admin/plan-snapshots' => [AdminPermission::PLANS_VIEW, AdminPermission::PLANS_MANAGE],
        '/admin/api/plans' => [AdminPermission::PLANS_VIEW, AdminPermission::PLANS_MANAGE],
        '/admin/api/plan-snapshots' => [AdminPermission::PLANS_VIEW, AdminPermission::PLANS_MANAGE],
        '/admin/orders' => [AdminPermission::ORDERS_VIEW, AdminPermission::ORDERS_MANAGE],
        '/admin/subscriptions' => [AdminPermission::ORDERS_VIEW, AdminPermission::ORDERS_MANAGE],
        '/admin/api/orders' => [AdminPermission::ORDERS_VIEW, AdminPermission::ORDERS_MANAGE],
        '/admin/api/subscriptions' => [AdminPermission::ORDERS_VIEW, AdminPermission::ORDERS_MANAGE],
        '/admin/coupons' => [AdminPermission::COUPONS_VIEW, AdminPermission::COUPONS_MANAGE],
        '/admin/api/coupons' => [AdminPermission::COUPONS_VIEW, AdminPermission::COUPONS_MANAGE],
        '/admin/affiliates' => [AdminPermission::AFFILIATES_VIEW, AdminPermission::AFFILIATES_MANAGE],
        '/admin/api/affiliates' => [AdminPermission::AFFILIATES_VIEW, AdminPermission::AFFILIATES_MANAGE],
        '/admin/api/payouts' => [AdminPermission::AFFILIATES_VIEW, AdminPermission::AFFILIATES_MANAGE],
        '/admin/users' => [AdminPermission::USERS_VIEW, AdminPermission::USERS_MANAGE],
        '/admin/api/users' => [AdminPermission::USERS_VIEW, AdminPermission::USERS_MANAGE],
        '/admin/workspaces' => [AdminPermission::WORKSPACES_VIEW, AdminPermission::WORKSPACES_MANAGE],
        '/admin/api/workspaces' => [AdminPermission::WORKSPACES_VIEW, AdminPermission::WORKSPACES_MANAGE],
        '/admin/plugins' => [AdminPermission::EXTENSIONS_VIEW, AdminPermission::EXTENSIONS_MANAGE],
        '/admin/themes' => [AdminPermission::EXTENSIONS_VIEW, AdminPermission::EXTENSIONS_MANAGE],
        '/admin/api/plugins' => [AdminPermission::EXTENSIONS_VIEW, AdminPermission::EXTENSIONS_MANAGE],
        '/admin/api/themes' => [AdminPermission::EXTENSIONS_VIEW, AdminPermission::EXTENSIONS_MANAGE],
        '/admin/settings' => [AdminPermission::SETTINGS_VIEW, AdminPermission::SETTINGS_MANAGE],
        '/admin/api/options' => [AdminPermission::SETTINGS_VIEW, AdminPermission::SETTINGS_MANAGE],
        '/admin/status' => [AdminPermission::SYSTEM_VIEW, AdminPermission::SYSTEM_MANAGE],
        '/admin/update' => [AdminPermission::SYSTEM_VIEW, AdminPermission::SYSTEM_MANAGE],
        '/admin/api-docs' => [AdminPermission::SYSTEM_VIEW, AdminPermission::SYSTEM_MANAGE],
        '/admin/api-specs' => [AdminPermission::SYSTEM_VIEW, AdminPermission::SYSTEM_MANAGE],
    ];

    /**
     * Entries that name the right themselves, with the method they apply to
     * (« * » for all): sensitive actions, secret settings, read-only POSTs.
     *
     * @var array<string, AdminPermission>
     */
    private const ACTIONS = [
        '* /admin/roles' => AdminPermission::ROLES_MANAGE,
        '* /admin/api/roles' => AdminPermission::ROLES_MANAGE,
        '* /admin/audit' => AdminPermission::AUDIT_VIEW,
        '* /admin/api/audit' => AdminPermission::AUDIT_VIEW,
        'DELETE /admin/api/users/*' => AdminPermission::USERS_DELETE,
        'PATCH /admin/api/payouts/*' => AdminPermission::PAYOUTS_APPROVE,
        'POST /admin/api/payouts/*' => AdminPermission::PAYOUTS_APPROVE,
        'POST /admin/api/update' => AdminPermission::SYSTEM_UPDATE,
        'DELETE /admin/api/cache' => AdminPermission::SYSTEM_UPDATE,
        'POST /admin/api/orders/export' => AdminPermission::ORDERS_VIEW,
        'POST /admin/api/subscriptions/export' => AdminPermission::ORDERS_VIEW,
        'POST /admin/api/users/export' => AdminPermission::USERS_VIEW,
        'POST /admin/api/workspaces/export' => AdminPermission::WORKSPACES_VIEW,
        '* /admin/api/options/llms' => AdminPermission::SETTINGS_SECRETS,
        '* /admin/api/options/smtp' => AdminPermission::SETTINGS_SECRETS,
        '* /admin/api/options/openai' => AdminPermission::SETTINGS_SECRETS,
        '* /admin/api/options/elevenlabs' => AdminPermission::SETTINGS_SECRETS,
        '* /admin/api/options/gcp' => AdminPermission::SETTINGS_SECRETS,
        '* /admin/api/options/stabilityai' => AdminPermission::SETTINGS_SECRETS,
        '* /admin/api/options/pinecone' => AdminPermission::SETTINGS_SECRETS,
        '* /admin/api/options/composio' => AdminPermission::SETTINGS_SECRETS,
    ];

    /** Settings cards that show keys or secrets: AI providers, mail, payments, identities, Microsoft… */
    public const SECRET_SETTINGS = [
        'openai', 'cohere', 'anthropic', 'xai', 'ollama', 'aimlapi', 'elevenlabs', 'speechify', 'falai', 'luma',
        'stabilityai', 'gcp', 'azure', 'clipdrop', 'onesignal', 'serper', 'searchapi', 'composio', 'mail', 'smtp',
        'payments', 'recaptcha', 'storage', 'cdn', 'embeddings', 'vector-databases', 'identity-providers',
        'microsoft', 'pinecone', 'llms',
    ];

    /** @var list<array{0: list<string>, 1: string, 2: AdminPermission|array{AdminPermission, AdminPermission}}>|null */
    private ?array $entries = null;

    /** The right this request needs; null when the table does not know the URL. */
    public function required(string $path, string $method): ?AdminPermission
    {
        $method = strtoupper($method);
        $target = $this->bestEntry($path, $method);
        if ($target === null || $target instanceof AdminPermission) {
            return $target;
        }

        return in_array($method, self::READ_METHODS, true) ? $target[0] : $target[1];
    }

    /** The module a page belongs to, for the menu; null for an unknown page. */
    public function module(string $path): ?string
    {
        $permission = $this->required($path, 'GET');

        return $permission === null ? null : explode('.', $permission->value)[1];
    }

    /** @return AdminPermission|array{AdminPermission, AdminPermission}|null */
    private function bestEntry(string $path, string $method): AdminPermission|array|null
    {
        $best = null;
        $bestScore = -1;
        foreach ($this->entries() as [$methods, $pattern, $target]) {
            $depth = $this->depth($pattern, $path);
            if ($depth === null || !in_array($method, $methods, true)) {
                continue;
            }
            // Same depth: an entry naming its method beats the module of the prefix.
            $score = $depth * 2 + (count($methods) === 1 ? 1 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $target;
            }
        }

        return $best;
    }

    /** @return list<array{0: list<string>, 1: string, 2: AdminPermission|array{AdminPermission, AdminPermission}}> */
    private function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }
        $entries = [];
        foreach (self::MODULES as $pattern => $pair) {
            $entries[] = [self::ALL_METHODS, $pattern, $pair];
        }
        foreach (self::ACTIONS as $key => $permission) {
            [$method, $pattern] = explode(' ', $key, 2);
            $entries[] = [$method === '*' ? self::ALL_METHODS : [$method], $pattern, $permission];
        }
        foreach (self::SECRET_SETTINGS as $card) {
            $entries[] = [self::ALL_METHODS, '/admin/settings/' . $card, AdminPermission::SETTINGS_SECRETS];
        }
        $this->entries = $entries;

        return $entries;
    }

    /** The number of segments the pattern covers, or null when it does not cover the path. */
    private function depth(string $pattern, string $path): ?int
    {
        $exact = str_ends_with($pattern, '$');
        $parts = explode('/', trim(rtrim($pattern, '$'), '/'));
        $segments = explode('/', trim($path, '/'));
        $covered = count($parts);
        if ($covered > count($segments) || ($exact && $covered !== count($segments))) {
            return null;
        }
        foreach ($parts as $index => $part) {
            if ($part !== '*' && $part !== $segments[$index]) {
                return null;
            }
        }

        return $covered;
    }
}
