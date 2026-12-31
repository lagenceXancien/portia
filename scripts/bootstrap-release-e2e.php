<?php

declare(strict_types=1);

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Option\Application\Commands\SaveOptionCommand;
use Presentation\RequestHandlers\Installation\SchemeApi;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Password;

$root = dirname(__DIR__);
$mysql = getenv('AVATAWORK_MYSQL_QUALIFICATION') === '1';
if ($mysql && (getenv('DB_NAME') !== 'avatawork_test' || getenv('DB_HOST') !== '127.0.0.1' || getenv('ENVIRONMENT') !== 'test')) {
    throw new RuntimeException('isolated_mysql_only');
}
$databasePath = trim((string) getenv('AVATAWORK_E2E_SQLITE_PATH'));
$email = trim((string) getenv('AVATAWORK_E2E_EMAIL'));
$password = (string) getenv('AVATAWORK_E2E_PASSWORD');
$providerBaseUrl = trim((string) getenv(
    'AVATAWORK_E2E_PROVIDER_BASE_URL'
));
$providerApiKey = trim((string) getenv(
    'AVATAWORK_E2E_PROVIDER_API_KEY'
));

foreach (
    [
        'AVATAWORK_E2E_SQLITE_PATH' => $databasePath,
        'AVATAWORK_E2E_EMAIL' => $email,
        'AVATAWORK_E2E_PASSWORD' => $password,
        'AVATAWORK_E2E_PROVIDER_BASE_URL' => $providerBaseUrl,
        'AVATAWORK_E2E_PROVIDER_API_KEY' => $providerApiKey,
    ] as $name => $value
) {
    if ($value === '') {
        throw new RuntimeException('Missing required environment: ' . $name);
    }
}

if (file_exists($databasePath)) {
    throw new RuntimeException(
        'Refusing to overwrite the release E2E SQLite database.'
    );
}

$databaseDirectory = dirname($databasePath);
if (
    !is_dir($databaseDirectory)
    && !mkdir($databaseDirectory, 0700, true)
    && !is_dir($databaseDirectory)
) {
    throw new RuntimeException('Unable to create the E2E database directory.');
}

foreach (
    [
        'DB_DRIVER' => $mysql ? 'mysql' : 'sqlite',
        'SQLITE_PATH' => $databasePath,
        'ENVIRONMENT' => 'test',
        'DEBUG' => 'false',
        'CACHE' => 'false',
        'ACCESS_POLICY_MODE' => 'enforce',
    ] as $name => $value
) {
    $_ENV[$name] = $value;
    putenv($name . '=' . $value);
}

/** @var \Psr\Container\ContainerInterface $container */
$container = include $root . '/bootstrap/app.php';
/** @var EntityManagerInterface $entityManager */
$entityManager = $container->get(EntityManagerInterface::class);
$migrationFactory = \Shared\Infrastructure\Migrations\MigrationDependencyFactory::create($root, $entityManager);

if ($mysql) {
    if ($entityManager->getConnection()->createSchemaManager()->listTableNames() !== []) { throw new RuntimeException('empty_test_database_required'); }
    $input = new \Symfony\Component\Console\Input\ArrayInput([]); $input->setInteractive(false);
    $output = new \Symfony\Component\Console\Output\BufferedOutput();
    if ((new \Doctrine\Migrations\Tools\Console\Command\MigrateCommand($migrationFactory))->run($input, $output) !== 0) {
        throw new RuntimeException($output->fetch());
    }
    $entityManager->getConnection()->close();
} else {
    $scheme = new SchemeApi($entityManager, $root, $container->get(\Shared\Infrastructure\FileSystem\SafeFileRemover::class));
    $createFreshSchema = new ReflectionMethod($scheme, 'createFreshSqliteSchema');
    $createFreshSchema->invoke($scheme, $migrationFactory);
    $entityManager->getConnection()->executeStatement('PRAGMA journal_mode=WAL');
    $entityManager->getConnection()->executeStatement('PRAGMA busy_timeout=15000');
}

/** @var Dispatcher $dispatcher */
$dispatcher = $container->get(Dispatcher::class);
$saveOption = static function (
    string $key,
    array $value
) use ($dispatcher): void {
    $dispatcher->dispatch(new SaveOptionCommand(
        $key,
        json_encode(
            $value,
            JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
        )
    ));
};

$saveOption('mail', ['transport' => 'null', 'from' => ['address' => 'validation@example.test', 'name' => 'Validation locale']]);
// AVATAWORK_E2E_SHOWCASE opens every studio and tool, for screenshot passes;
// the release suite itself leaves it unset so its credit budget stays exact.
$showcase = getenv('AVATAWORK_E2E_SHOWCASE') === '1';
$showcaseFeatures = $showcase ? [
    'imagine' => ['is_enabled' => true],
    'video' => ['is_enabled' => true],
    'composer' => ['is_enabled' => true],
    'transcriber' => ['is_enabled' => true],
    'voiceover' => ['is_enabled' => true],
    'writer' => ['is_enabled' => true],
    'community' => ['is_enabled' => true],
    // The REST API and its personal keys: what an MCP client signs with (studio-mcp).
    'api' => ['is_enabled' => true],
] : [];
$saveOption('features', $showcaseFeatures + [
    'chat' => [
        'is_enabled' => true,
        'is_visible' => true,
        'max_tool_rounds' => 4,
        // Le banc exerce le mode agent d'un assistant ordinaire, qui se crée
        // et se configure depuis l'application.
        'custom_assistants' => ['is_enabled' => true],
        'temporary_chat' => [
            'is_enabled' => false,
            'retention_days' => 1,
        ],
    ],
    'brainstorm' => [
        'is_enabled' => true,
    ],
    'tools' => [
        'memory' => ['is_enabled' => true],
        'chat_history' => ['is_enabled' => true],
        'web_import' => ['is_enabled' => true],
        'web_monitor' => ['is_enabled' => true],
    ],
]);
// Showcase: six Composio toolkits opened from the catalogue, name, logo and
// description stored, so the connector screens render without calling
// Composio. The order is the order they were opened in: hubspot is newest.
if ($showcase) {
    $toolkit = static fn (string $name, string $slug, string $description): array => ['mode' => 'read', 'auth_config_id' => 'ac_showcase_' . $slug,
        'name' => $name, 'logo' => 'https://logos.composio.dev/api/' . $slug, 'description' => $description, 'category' => 'showcase'];
    $saveOption('composio', ['toolkits' => [
        'gmail' => $toolkit('Gmail', 'gmail', 'Read and send email.'),
        'outlook' => $toolkit('Outlook', 'outlook', 'Microsoft email and calendar.'),
        'notion' => $toolkit('Notion', 'notion', 'Notes, docs and wikis in one workspace.'),
        'slack' => $toolkit('Slack', 'slack', 'Channels and messages for teams.'),
        'github' => $toolkit('GitHub', 'github', 'Code hosting and pull requests.'),
        'hubspot' => $toolkit('HubSpot', 'hubspot', 'CRM, marketing and sales.'),
    ]]);
}
if ($showcase) {
    // The Image studio's model (run-release-authenticated-e2e.mjs): a dummy key, never sent anywhere.
    $saveOption('falai', ['api_key' => 'showcase-no-provider']);
}
$saveOption('billing', [
    'charge_for_data_units' => true,
]);
$saveOption('credit_rate', [
    'web_research' => 1,
    'text-embedding-3-small-input' => 1,
] + ($showcase ? ['fal-ai/nano-banana-pro' => 55] : []));
$saveOption('web_research', [
    'provider' => 'firecrawl',
    'firecrawl' => [
        'api_key' => $providerApiKey,
        'base_url' => $providerBaseUrl,
    ],
    'defaults' => [
        'map_limit' => 25,
        'crawl_limit' => 25,
        'crawl_max_limit' => 100,
    ],
]);

$plan = new PlanEntity(
    new Title('Release E2E'),
    new Price(0),
    BillingCycle::MONTHLY
);
$plan->setCreditCount(new CreditCount(1));
$plan->setConfig(new PlanConfig([
    'chat' => [
        'is_enabled' => true,
        'temporary_chat' => false,
    ],
    'memory' => [
        'is_enabled' => true,
        'max_memories_per_user' => 50,
        'auto_save_enabled' => true,
    ],
    'tools' => [
        'memory' => true,
        'chat_history' => true,
        'brainstorm' => true,
        'web_import' => true,
        'web_monitor' => true,
    ] + ($showcase ? ['generate_media' => true, 'canvas' => true, 'ask_questions' => true, 'composio' => true] : []),
] + ($showcase ? [
    'imagine' => ['is_enabled' => true],
    'video' => ['is_enabled' => true],
    'composer' => ['is_enabled' => true],
    'transcriber' => ['is_enabled' => true],
    'voiceover' => ['is_enabled' => true],
    'writer' => ['is_enabled' => true],
] : [])));
$entityManager->persist($plan);
$entityManager->flush();

$user = new UserEntity(
    new Email($email),
    new FirstName('Release'),
    new LastName('Validation')
);
$user->setPassword(new Password($password));
// An administrator holds a role since the admin roles (lot 1): the system one, created by the migrations.
$superAdministrator = $entityManager->getRepository(\User\Domain\Entities\AdminRoleEntity::class)->findOneBy(['isSystem' => true]);
if (!$superAdministrator instanceof \User\Domain\Entities\AdminRoleEntity) {
    fwrite(STDERR, "The admin roles migration has not run.\n");
    exit(1);
}
if ($showcase) {
    $user->setAdminRole($superAdministrator);
}
$user->verifyEmail($user->getEmailVerificationToken());
$entityManager->persist($user);
$entityManager->flush();

$workspace = $user->getCurrentWorkspace();
$subscription = new SubscriptionEntity(
    $workspace,
    $plan->getSnapshot()
);
$workspace->subscribe($subscription);
$entityManager->persist($subscription);
$entityManager->flush();

// Independent cookie sessions exercise membership and tenant isolation through HTTP.
foreach (['member', 'outsider', 'administrator'] as $role) {
    $participant = new UserEntity(new Email($role . '-' . $email), new FirstName($role), new LastName('Validation'));
    $participant->setPassword(new Password($password));
    $participant->verifyEmail($participant->getEmailVerificationToken());
    $entityManager->persist($participant);
    if ($role === 'administrator') { $participant->setAdminRole($superAdministrator); }
    if ($role === 'member') {
        $workspace->addUser($participant);
        $participant->setCurrentWorkspace($workspace);
        $entityManager->persist(new \Workspace\Domain\Entities\WorkspaceMembershipEntity($workspace, $participant, \Workspace\Domain\ValueObjects\WorkspaceMembershipRole::EDITOR));
    }
}
$entityManager->flush();

// A shared space of its own, for process-sheet.spec.ts: processes are made there, by its owner and whoever they allow.
$making = [];
foreach (['maker', 'colleague'] as $role) {
    $person = new UserEntity(new Email($role . '-' . $email), new FirstName(ucfirst($role)), new LastName('Validation'));
    $person->setPassword(new Password($password));
    $person->verifyEmail($person->getEmailVerificationToken());
    $entityManager->persist($person);
    $making[$role] = $person;
}
$entityManager->flush();
$sharedSpace = $making['maker']->createWorkspace(new \Workspace\Domain\ValueObjects\Name('Release shared'));
$entityManager->persist($sharedSpace);
// Its plan lets the owner make two Agents of their own; hidden, no other journey meets it.
$makersPlan = new PlanEntity(new Title('Release makers'), new Price(0), BillingCycle::MONTHLY);
$makersPlan->setStatus(\Billing\Domain\ValueObjects\Status::HIDDEN);
$makersPlan->setConfig(new PlanConfig(['owned_agents' => 2] + json_decode((string) json_encode($plan->getConfig()), true)));
$entityManager->persist($makersPlan);
$entityManager->flush();
$sharedSubscription = new SubscriptionEntity($sharedSpace, $makersPlan->getSnapshot());
$sharedSpace->subscribe($sharedSubscription);
$entityManager->persist($sharedSubscription);
$sharedSpace->addUser($making['colleague']);
$making['colleague']->setCurrentWorkspace($sharedSpace);
$entityManager->persist(new \Workspace\Domain\Entities\WorkspaceMembershipEntity($sharedSpace, $making['colleague'], \Workspace\Domain\ValueObjects\WorkspaceMembershipRole::EDITOR));
$entityManager->flush();

require_once $root . '/scripts/qa-mission-credits.php';
$creditChecks = verifyMissionCredits($container);
require_once $root . '/scripts/qa-mission-settlement-races.php';
$settlementRaces = verifyMissionSettlementRaces($container);
$missionOwner = new UserEntity(new Email('mission-' . $email), new FirstName('Mission'), new LastName('Validation'));
$missionOwner->setPassword(new Password($password)); $missionOwner->verifyEmail($missionOwner->getEmailVerificationToken());
$entityManager->persist($missionOwner); $entityManager->flush();
$missionWorkspace = $missionOwner->getCurrentWorkspace();
$missionSubscription = new SubscriptionEntity($missionWorkspace, $plan->getSnapshot());
$missionWorkspace->subscribe($missionSubscription); $entityManager->persist($missionSubscription); $entityManager->flush();
$missionDocument = new \Ai\Domain\Entities\DocumentEntity($missionWorkspace, $missionOwner, new \Ai\Domain\ValueObjects\Model('uploaded-document'), new \Ai\Domain\ValueObjects\Title('Source du parcours financier'));
$missionDocument->setContent(new \Ai\Domain\ValueObjects\Content('Contenu accessible uniquement au propriétaire de la mission de test.'));
$entityManager->persist($missionDocument); $entityManager->flush();
$restricted = new \Ai\Domain\Entities\DocumentEntity($workspace, $user, new \Ai\Domain\ValueObjects\Model('uploaded-document'), new \Ai\Domain\ValueObjects\Title('Livrable restreint du banc'));
$restricted->setContent(new \Ai\Domain\ValueObjects\Content('Version soumise à un examen humain.'));
$restricted->addMeta('agent_privacy_review', ['required' => true, 'reason' => 'local_test_fixture', 'subject_digests' => []]);
$entityManager->persist($restricted); $entityManager->flush();

// Showcase: a finished batch of two images and a finished video, their files
// on the bench's own storage, so a download button can be clicked without any
// generation (#449, studio-download-names).
if ($showcase) {
    $cdn = $container->get(\Shared\Infrastructure\FileSystem\CdnInterface::class);
    $store = static function (string $extension, string $bytes) use ($cdn, $workspace, $user): array {
        $key = $cdn->generatePath($extension, $workspace, $user);
        $cdn->write($key, $bytes);

        return [
            new \File\Domain\ValueObjects\Storage($cdn->getAdapterLookupKey()),
            new \File\Domain\ValueObjects\ObjectKey($key),
            new \File\Domain\ValueObjects\Url((string) $cdn->getUrl($key)),
            new \File\Domain\ValueObjects\Size(strlen($bytes)),
        ];
    };
    // 1×1 PNG.
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $batch = new \Ai\Domain\Entities\ImageEntity($workspace, $user, new \Ai\Domain\ValueObjects\Model('fal-ai/nano-banana-pro'));
    $batch->setTitle(new \Ai\Domain\ValueObjects\Title('Affiche du banc'));
    $batch->setRequestParams(\Ai\Domain\ValueObjects\RequestParams::fromArray(['prompt' => 'Une affiche pour le banc']));
    foreach ([0, 1] as $index) {
        $file = new \File\Domain\Entities\ImageFileEntity(
            ...$store('png', $png),
            ...[
                new \File\Domain\ValueObjects\Width(1),
                new \File\Domain\ValueObjects\Height(1),
                new \File\Domain\ValueObjects\BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
            ],
        );
        $file->addMeta('output_index', $index);
        $batch->addOutputFile($file);
    }
    $batch->setState(\Ai\Domain\ValueObjects\State::COMPLETED);
    $entityManager->persist($batch);

    $clip = new \Ai\Domain\Entities\VideoEntity($workspace, $user, new \Ai\Domain\ValueObjects\Model('bytedance/seedance-2.5'));
    $clip->setTitle(new \Ai\Domain\ValueObjects\Title('Chien du banc'));
    $clip->setRequestParams(\Ai\Domain\ValueObjects\RequestParams::fromArray(['prompt' => 'Un chien sur la plage']));
    $clip->setOutputFile(new \File\Domain\Entities\FileEntity(
        ...$store('webm', (string) file_get_contents($root . '/tests/Fixtures/media/clip.webm')),
    ));
    $clip->setState(\Ai\Domain\ValueObjects\State::COMPLETED);
    $entityManager->persist($clip);

    // Two videos of one Studio batch (« 2 times », one mark), the second with a cover:
    // they download as _1 and _2, the cover with « cover » (#718).
    foreach ([1, 2] as $take) {
        $lot = new \Ai\Domain\Entities\VideoEntity($workspace, $user, new \Ai\Domain\ValueObjects\Model('bytedance/seedance-2.5'));
        $lot->setTitle(new \Ai\Domain\ValueObjects\Title('Chien du lot'));
        $lot->setRequestParams(\Ai\Domain\ValueObjects\RequestParams::fromArray(['prompt' => 'Un chien en lot', 'batch' => 'bench-batch-718']));
        $lot->setOriginalDates(new DateTimeImmutable(sprintf('-%d minutes', 10 - $take)));
        $lot->setOutputFile(new \File\Domain\Entities\FileEntity(
            ...$store('webm', (string) file_get_contents($root . '/tests/Fixtures/media/clip.webm')),
        ));
        if ($take === 2) {
            $lot->setCoverImage(new \File\Domain\Entities\ImageFileEntity(
                ...$store('png', $png),
                ...[
                    new \File\Domain\ValueObjects\Width(1),
                    new \File\Domain\ValueObjects\Height(1),
                    new \File\Domain\ValueObjects\BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
                ],
            ));
        }
        $lot->setState(\Ai\Domain\ValueObjects\State::COMPLETED);
        $entityManager->persist($lot);
    }
    $entityManager->flush();
}

// Showcase: finished images of the bench user, none generated: the Studios'
// personal favorite (#451) stars and filters them.
if ($showcase) {
    foreach (['A', 'B', 'C'] as $suffix) {
        $benchImage = new \Ai\Domain\Entities\ImageEntity($workspace, $user, new \Ai\Domain\ValueObjects\Model('e2e-image-model'));
        $benchImage->setTitle(new \Ai\Domain\ValueObjects\Title('Banc favoris ' . $suffix));
        $benchImage->setOutputFile(new \File\Domain\Entities\ImageFileEntity(
            new \File\Domain\ValueObjects\Storage('e2e'),
            new \File\Domain\ValueObjects\ObjectKey('e2e/favorite-' . $suffix . '.png'),
            new \File\Domain\ValueObjects\Url('/assets/e2e-favorite-' . $suffix . '.png'),
            new \File\Domain\ValueObjects\Size(1),
            new \File\Domain\ValueObjects\Width(256),
            new \File\Domain\ValueObjects\Height(256),
            new \File\Domain\ValueObjects\BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));
        $benchImage->setState(\Ai\Domain\ValueObjects\State::COMPLETED);
        $entityManager->persist($benchImage);
    }
    $entityManager->flush();
}

// Disposable schema fixture, not evidence of a provider capability or tariff.
// Its synthetic model has no real provider; the test container replaces AgentsClient.
$modelProfile = ['qualified' => true, 'environment' => ['type' => 'none'], 'tools' => [],
    'credits' => ['input' => 0.001, 'cached_input' => 0.001, 'output' => 0.001, 'sandbox' => 0, 'web_search' => 0]];
$modelProfile['tools']['read_document'] = ['handler' => 'source', 'read_only' => true, 'credits' => 0.001,
    'description' => 'Lire une source sélectionnée dans le banc local',
    'parameters' => ['type' => 'object', 'properties' => ['source_index' => ['type' => 'integer']], 'required' => ['source_index'], 'additionalProperties' => false]];
$modelProfile['qualification'] = ['passed' => true, 'evidence' => 'DISPOSABLE-LOCAL-TEST-FIXTURE-NOT-REAL-EVIDENCE',
    'fingerprint' => \AgentWork\Infrastructure\RuntimeProfile::combination('avatawork-e2e-agent', $modelProfile)];
file_put_contents((string) env('AGENT_WORK_PROFILE'), json_encode(['enabled' => true, 'stage' => 'recette',
    'workspace_ids' => [(string) $workspace->getId(), (string) $missionWorkspace->getId(), (string) $sharedSpace->getId()], 'max_concurrent_missions' => 1, 'worker_concurrency' => 1,
    'poll_seconds' => 1, 'max_mission_seconds' => 300, 'trace_retention_days' => 1,
    'models' => ['avatawork-e2e-agent' => $modelProfile]], JSON_THROW_ON_ERROR));

// What a space's own Agent runs on, for the one process-sheet.spec.ts makes: the same synthetic model, no provider.
$ownProfile = array_diff_key($modelProfile, ['qualification' => 1])
    + ['provider' => \AgentWork\Domain\Provider::OPENAI, 'instructions' => 'Banc local.'];
$ownProfile['qualification'] = ['kind' => 'real'] + $modelProfile['qualification'];
$ownProfile['qualification']['fingerprint'] = \AgentWork\Infrastructure\RuntimeProfile::combination('avatawork-e2e-agent', $ownProfile);
$container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class)->create('runtime_profile', 'platform', (string) $user->getId(), 'avatawork-e2e-agent',
    ['model' => 'avatawork-e2e-agent', 'label' => 'Fournisseur simulé local', 'profile' => $ownProfile], status: 'published');
$ownBase = 'environment:' . \AgentWork\Infrastructure\Persistence\MissionStore::fingerprint([\AgentWork\Domain\Provider::OPENAI, $ownProfile['environment']]);
$container->get(\AgentWork\Infrastructure\RuntimeProfile::class)
    ->configure('client_base', [\AgentWork\Domain\Provider::OPENAI => ['environment' => $ownBase, 'resources' => []]], (string) $user->getId());

echo json_encode([
    'mission_credit_checks' => $creditChecks,
    'mission_settlement_races' => $settlementRaces,
    'mission_source_id' => (string) $missionDocument->getId(),
    'database' => $databasePath,
    'user_id' => (string) $user->getId(),
    'workspace_id' => (string) $workspace->getId(),
    'plan_id' => (string) $plan->getId(),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
