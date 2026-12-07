<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

/**
 * What a back-office role may open: for each module of the admin a « view »
 * right (pages and read API calls) and a « manage » right (writes), plus a
 * few sensitive actions kept apart. The list is fixed and shipped with the
 * code; the admin assembles roles from it, never invents a right
 * (custom admin roles, lot 1, 22/10).
 *
 * A key reads admin.<module>.<action>. The enum carries no method: the
 * compatibility sniff of phpcs misreads $this inside an enum.
 */
enum AdminPermission: string
{
    case DASHBOARD_VIEW = 'admin.dashboard.view';
    case DASHBOARD_MANAGE = 'admin.dashboard.manage';
    case ANALYTICS_VIEW = 'admin.analytics.view';
    case ANALYTICS_MANAGE = 'admin.analytics.manage';
    case FEEDBACK_VIEW = 'admin.feedback.view';
    case FEEDBACK_MANAGE = 'admin.feedback.manage';
    case CATALOG_VIEW = 'admin.catalog.view';
    case CATALOG_MANAGE = 'admin.catalog.manage';
    case ASSISTANTS_VIEW = 'admin.assistants.view';
    case ASSISTANTS_MANAGE = 'admin.assistants.manage';
    case AGENTS_VIEW = 'admin.agents.view';
    case AGENTS_MANAGE = 'admin.agents.manage';
    case CONNECTORS_VIEW = 'admin.connectors.view';
    case CONNECTORS_MANAGE = 'admin.connectors.manage';
    case VOICES_VIEW = 'admin.voices.view';
    case VOICES_MANAGE = 'admin.voices.manage';
    case MODELS_VIEW = 'admin.models.view';
    case MODELS_MANAGE = 'admin.models.manage';
    case PLANS_VIEW = 'admin.plans.view';
    case PLANS_MANAGE = 'admin.plans.manage';
    case ORDERS_VIEW = 'admin.orders.view';
    case ORDERS_MANAGE = 'admin.orders.manage';
    case COUPONS_VIEW = 'admin.coupons.view';
    case COUPONS_MANAGE = 'admin.coupons.manage';
    case AFFILIATES_VIEW = 'admin.affiliates.view';
    case AFFILIATES_MANAGE = 'admin.affiliates.manage';
    case USERS_VIEW = 'admin.users.view';
    case USERS_MANAGE = 'admin.users.manage';
    case WORKSPACES_VIEW = 'admin.workspaces.view';
    case WORKSPACES_MANAGE = 'admin.workspaces.manage';
    case EXTENSIONS_VIEW = 'admin.extensions.view';
    case EXTENSIONS_MANAGE = 'admin.extensions.manage';
    case SETTINGS_VIEW = 'admin.settings.view';
    case SETTINGS_MANAGE = 'admin.settings.manage';
    case SYSTEM_VIEW = 'admin.system.view';
    case SYSTEM_MANAGE = 'admin.system.manage';

    // Sensitive actions: unchecked on every template, held by the system role only.
    case ROLES_MANAGE = 'admin.roles.manage';
    case SETTINGS_SECRETS = 'admin.settings.secrets';
    case USERS_DELETE = 'admin.users.delete';
    case PAYOUTS_APPROVE = 'admin.payouts.approve';
    case SYSTEM_UPDATE = 'admin.system.update';
    case CONTENT_BYPASS = 'admin.content.bypass';
    case ALERTS_RECEIVE = 'admin.alerts.receive';
    case AUDIT_VIEW = 'admin.audit.view';
    case LIMITS_BYPASS = 'admin.limits.bypass';

    /** The modules of the admin, in the order of the menu. */
    public const MODULES = [
        'dashboard', 'analytics', 'feedback', 'catalog', 'assistants', 'agents', 'connectors', 'voices',
        'models', 'plans', 'orders', 'coupons', 'affiliates', 'users', 'workspaces', 'extensions',
        'settings', 'system',
    ];

    /** The modules as the roles screen groups them, by section of the admin menu (lot 3). */
    public const SECTIONS = [
        'General' => ['dashboard', 'analytics', 'feedback'],
        'AI' => ['catalog', 'assistants', 'agents', 'connectors', 'voices', 'models'],
        'Billing' => ['plans', 'orders', 'coupons'],
        'Affiliates' => ['affiliates'],
        'Accounts' => ['users', 'workspaces'],
        'Platform' => ['extensions', 'settings', 'system'],
    ];

    /** One sentence per sensitive action on the roles screen; the French one lives in the .po. */
    public const HELP = [
        'admin.roles.manage' => 'Create, edit, duplicate and delete roles, and give a role to an account. '
            . 'Whoever holds it can give themselves every right: in practice, it is a super administrator.',
        'admin.settings.secrets' => 'Open and change the settings that hold keys or secrets: AI providers, mail, '
            . 'payments, identity providers, Microsoft.',
        'admin.users.delete' => 'Delete an account and its data. It cannot be undone.',
        'admin.payouts.approve' => 'Approve or reject a payout requested by an affiliate.',
        'admin.system.update' => 'Install an update of the platform and clear its cache.',
        'admin.content.bypass' => "Open the content and the workspaces of users without being a member.",
        'admin.alerts.receive' => 'Receive the alerts of the AI providers and of the operators.',
        'admin.audit.view' => 'Read the log of the changes made in the back-office: roles, assignments, accounts.',
        'admin.limits.bypass' => 'Create shared workspaces beyond what the plan allows. A limit set on the account '
            . 'itself still applies.',
    ];

    /** Keys of the sensitive actions: a « manage » never implies them. */
    public const SENSITIVE = [
        'admin.roles.manage', 'admin.settings.secrets', 'admin.users.delete', 'admin.payouts.approve',
        'admin.system.update', 'admin.content.bypass', 'admin.alerts.receive', 'admin.audit.view',
        'admin.limits.bypass',
    ];

    /**
     * Option groups that carry keys or secrets. Writing one of them through
     * the settings API asks for SETTINGS_SECRETS, whatever else the request
     * carries: Api/Options saves several groups in one call.
     */
    public const SECRET_OPTION_GROUPS = [
        'openai', 'anthropic', 'cohere', 'xai', 'ollama', 'aimlapi', 'elevenlabs', 'speechify', 'falai', 'kie',
        'luma', 'stabilityai', 'gcp', 'azure', 'clipdrop', 'serper', 'searchapi', 'currencyapi', 'composio',
        'embeddings', 'smtp', 'microsoft', 'pinecone', 'recaptcha', 'onesignal', 'cdn',
        'google', 'linkedin', 'github', 'facebook',
    ];

    /** English wording by module or sensitive key; the French one lives in the .po, keyed by this msgid. */
    public const LABELS = [
        'dashboard' => 'Dashboard',
        'analytics' => 'Analytics and usage logs',
        'feedback' => 'Result feedback',
        'catalog' => 'Categories, templates and seeds',
        'assistants' => 'Assistants and coach',
        'agents' => 'Agents, routines and missions',
        'connectors' => 'Connectors',
        'voices' => 'Voices',
        'models' => 'Models, provider alerts and watch',
        'plans' => 'Plans',
        'orders' => 'Orders and subscriptions',
        'coupons' => 'Coupons',
        'affiliates' => 'Affiliates and payouts',
        'users' => 'Users',
        'workspaces' => 'Workspaces',
        'extensions' => 'Plugins and themes',
        'settings' => 'Settings without secrets',
        'system' => 'Status and update',
        'admin.roles.manage' => 'Create, edit and assign admin roles',
        'admin.settings.secrets' => 'Settings with keys or secrets',
        'admin.users.delete' => 'Delete an account',
        'admin.payouts.approve' => 'Approve an affiliate payout',
        'admin.system.update' => 'Run an update or clear the cache',
        'admin.content.bypass' => "Open users' content and workspaces",
        'admin.alerts.receive' => 'Receive provider and operator alerts',
        'admin.audit.view' => 'Read the back-office log',
        'admin.limits.bypass' => 'Not held to the plan limits',
    ];
}
