<?php

declare(strict_types=1);

// The Agent of the on-screen checks. No model answers: the scenario plays it (tests/Support/FakeClaude.php).
// Standard input: a JSON list of steps, [name, arguments]. Standard output: what the engine was told, as JSON.
use AgentWork\Application\{AgentDefinitions, MissionRunner};
use AgentWork\Domain\{AuthorizationMode, Provider};
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Billing\Domain\Entities\{PlanEntity, SubscriptionEntity};
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Tests\Support\FakeClaude;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, Language, LastName, Password};

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
if (
    getenv('ENVIRONMENT') !== 'test'
    || getenv('AVATAWORK_E2E_RELEASE_AUTHENTICATED') !== '1'
    || getenv('AVATAWORK_E2E_DETERMINISTIC_AGENTS') !== '1'
) {
    throw new RuntimeException('test_fixture_only');
}
$container = require $root . '/bootstrap/app.php';
require_once $root . '/tests/Support/FakeClaude.php';
// The application keeps its errors for its log: here, whoever runs the scenario reads them.
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error . PHP_EOL);
    exit(1);
});

$store = $container->get(MissionStore::class);
$engine = getenv('AVATAWORK_E2E_RUNTIME_ROOT') . '/simulated-claude';
$model = 'claude-opus-5-6';

/** A person with credits, in a workspace of their own where one Agent works. */
$open = static function (string $email, string $agent) use ($container, $store, $model): void {
    $manager = $container->get(EntityManagerInterface::class);
    $person = $manager->getRepository(UserEntity::class)->findOneBy(['email.value' => $email]);
    if ($person === null) {
        $person = new UserEntity(new Email($email), new FirstName('Conversation'), new LastName('Validation'));
        $person->setPassword(new Password((string) getenv('AVATAWORK_E2E_PASSWORD')));
        $person->setLanguage(new Language('fr-FR'));
        $person->verifyEmail($person->getEmailVerificationToken());
        $manager->persist($person);
        $manager->flush();
    }
    $workspace = $person->getCurrentWorkspace();
    if ($workspace->getSubscription() === null) {
        $plan = $manager->getRepository(PlanEntity::class)->findOneBy([]);
        $subscription = new SubscriptionEntity($workspace, $plan->getSnapshot());
        $workspace->subscribe($subscription);
        $manager->persist($subscription);
        $workspace->setCreditCount(new CreditCount(100000));
        $manager->flush();
    }
    $runtime = $container->get(RuntimeProfile::class);
    $runtime->configure(
        'workspace_ids',
        [...$runtime->get('workspace_ids', []), (string) $workspace->getId()],
        (string) $person->getId(),
    );
    $profile = ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => 'Rends compte simplement.',
        'environment' => ['type' => 'anthropic_hosted'], 'capabilities' => ['images' => true], 'tools' => [],
        'credits' => array_fill_keys(
            ['input', 'cached_input', 'output', 'cache_write_5m', 'cache_write_1h', 'runtime_second', 'web_search'],
            0.001,
        ) + ['credits_per_usd' => 1100],
        'native_tools' => [['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => true]]]];
    $profile['qualification'] = ['passed' => true, 'evidence' => 'DISPOSABLE-LOCAL-TEST-FIXTURE-NOT-REAL-EVIDENCE',
        'fingerprint' => RuntimeProfile::combination($model, $profile)];
    $store->create(
        'runtime_profile',
        'platform',
        (string) $person->getId(),
        $model,
        ['model' => $model, 'label' => 'Claude Opus 5.6', 'profile' => $profile],
        status: 'published',
    );
    // Only an administrator of the platform publishes an Agent for everyone.
    $administrator = $manager->getRepository(UserEntity::class)
        ->findOneBy(['email.value' => 'administrator-' . getenv('AVATAWORK_E2E_EMAIL')]);
    $container->get(AgentDefinitions::class)->save($administrator, [
        'name' => $agent, 'description' => 'Fait ce qu’on lui demande.', 'usage' => 'Tout travail à mener.',
        'provider' => Provider::ANTHROPIC, 'model' => $model, 'instructions' => 'Fais ce qu’on te demande.',
        'resources' => [], 'status' => true, 'tools' => [],
        'environment' => 'environment:' . MissionStore::fingerprint([Provider::ANTHROPIC, $profile['environment']]),
        'modes' => [AuthorizationMode::MANUAL, AuthorizationMode::AUTO, AuthorizationMode::BYPASS, AuthorizationMode::PLAN],
    ], 'e2e-agent-' . $agent);
};
/** What the engine loop does in the background: it looks at every work that is due. */
$work = static function (int $times = 1) use ($container, $store): void {
    while ($times-- > 0) {
        foreach ($store->withStatus('run', 'active') as $run) {
            $container->get(MissionRunner::class)->tick($run['id']);
        }
    }
};
/** A step stopped for a value, as the engine leaves it when a field of an application has none. */
$stop = static function (string $runId, string $nodeId, array $stopped) use ($store): void {
    $run = $store->get($runId);
    $run['status'] = 'blocked';
    $run['payload']['steps'][$nodeId] = ['status' => 'blocked'] + $stopped + $run['payload']['steps'][$nodeId];
    $store->save($run);
};
foreach (json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as [$step, $arguments]) {
    match ($step) {
        'open' => $open(...$arguments),
        'work' => $work(...$arguments),
        'stop' => $stop(...$arguments),
        default => FakeClaude::shared($engine, static fn (FakeClaude $claude): mixed => $claude->{$step}(...$arguments)),
    };
}
$told = static fn (FakeClaude $claude): array => $claude->sessions === []
    ? ['sessions' => 0, 'status' => '', 'heard' => [], 'results' => []]
    : ['sessions' => count($claude->sessions), 'status' => $claude->current()['status'], 'heard' => $claude->heard(),
        'results' => array_map(
            static fn (array $event): string => implode("\n\n", array_column($event['content'], 'text')),
            $claude->sent('user.custom_tool_result'),
        )];
echo json_encode(FakeClaude::shared($engine, $told), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL;
