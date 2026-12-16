<?php

declare(strict_types=1);

use Affiliate\Infrastructure\AffiliateModuleBootstrapper;
use Access\Infrastructure\AccessModuleBootstrapper;
use Ai\Infrastructure\AiModuleBootstrapper;
use Assistant\Infrastructure\AssistantModuleBootstrapper;
use ClientPresentation\Infrastructure\ClientPresentationModuleBootstrapper;
use Composio\Infrastructure\ComposioModuleBootstrapper;
use Import\Infrastructure\ImportModuleBootstrapper;
use Mcp\Infrastructure\McpModuleBootstrapper;
use Category\Infrastructure\CategoryModuleBootstrapper;
use Billing\Infrastructure\BillingModuleBootstrapper;
use Chatbot\Infrastructure\ChatbotModuleBootstrapper;
use Dataset\Infrastructure\DatasetModuleBootstrapper;
use File\Infrastructure\FileModuleBootstrapper;
use Option\Infrastructure\OptionModuleBootstrapper;
use Plugin\Infrastructure\PluginModuleBootstrapper;
use Progression\Infrastructure\ProgressionModuleBootstrapper;
use Rag\Infrastructure\RagModuleBootstrapper;
use Preset\Infrastructure\PresetModuleBootstrapper;
use Shared\Infrastructure\Bootstrappers\ConsoleBootstrapper;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use Shared\Infrastructure\Bootstrappers\FileSystemBootstrapper;
use Shared\Infrastructure\Bootstrappers\MailerBootstrapper;
use Shared\Infrastructure\Bootstrappers\PreferencesBootstrapper;
use Shared\Infrastructure\Bootstrappers\RoutingBootstrapper;
use Stat\Infrastructure\StatModuleBootstrapper;
use User\Infrastructure\AdminRoleBootstrapper;
use User\Infrastructure\UserModuleBootstrapper;
use Microsoft\Infrastructure\MicrosoftModuleBootstrapper;
use VisualStudio\Infrastructure\VisualStudioModuleBootstrapper;
use Voice\Infrastructure\VoiceModuleBootstrapper;
use WorkFolder\Infrastructure\WorkFolderModuleBootstrapper;
use Workspace\Infrastructure\WorkspaceModuleBootstrapper;

return [
    FileSystemBootstrapper::class,
    DoctrineBootstrapper::class,

    AccessModuleBootstrapper::class,
    \Realtime\Infrastructure\RealtimeModuleBootstrapper::class, // before every module that rings a subscriber

    WorkspaceModuleBootstrapper::class,
    OptionModuleBootstrapper::class,
    UserModuleBootstrapper::class,
    AdminRoleBootstrapper::class,
    MicrosoftModuleBootstrapper::class,
    ComposioModuleBootstrapper::class,
    RagModuleBootstrapper::class,
    DatasetModuleBootstrapper::class,
    CategoryModuleBootstrapper::class,
    PresetModuleBootstrapper::class,
    BillingModuleBootstrapper::class,
    VoiceModuleBootstrapper::class,
    AiModuleBootstrapper::class,
    \AgentWork\Infrastructure\AgentWorkModuleBootstrapper::class,
    McpModuleBootstrapper::class, // after Ai: attaches to its tool collection
    \Companion\Infrastructure\CompanionModuleBootstrapper::class, // after Ai: offers the Chat a tool
    ImportModuleBootstrapper::class,
    StatModuleBootstrapper::class,
    WorkFolderModuleBootstrapper::class,
    ClientPresentationModuleBootstrapper::class,
    ProgressionModuleBootstrapper::class,
    VisualStudioModuleBootstrapper::class,
    AssistantModuleBootstrapper::class,
    AffiliateModuleBootstrapper::class,
    FileModuleBootstrapper::class,
    ChatbotModuleBootstrapper::class,

    ConsoleBootstrapper::class,
    RoutingBootstrapper::class,
    MailerBootstrapper::class,

    PluginModuleBootstrapper::class,
    PreferencesBootstrapper::class,
];
