<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentBase;
use AgentWork\Application\AgentComposition;
use AgentWork\Application\AgentManagedResources;
use AgentWork\Application\AgentSkills;
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\Anthropic\ManagedAgentsClient;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\PrivateStorage;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Support\Fixtures;
use User\Domain\Entities\AdminRoleEntity;

/** The base every Agent runs on (B1, 25/12): what it lacks is said, and one press puts it there. */
final class AgentBaseTest extends TestCase
{
    public function testWhatTheBaseLacksIsSaidThenPutThere(): void
    {
        $previous = $_ENV['INTERNAL_KNOWLEDGE_MODELS'] ?? null;
        $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = AgentBase::ADVISOR;
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($database->getDatabasePlatform()) as $sql) {
            $database->executeStatement($sql);
        }
        $store = new MissionStore($database);
        [$admin] = Fixtures::userAndWorkspace();
        $admin->setAdminRole(AdminRoleEntity::superAdministrator());
        // Two models whose terminals are not set the same way: the base of one must do for the other.
        $models = ['claude-sonnet-5-6' => self::profile(true), 'claude-opus-5-6' => self::profile(false)];
        $runtime = new RuntimeProfile(['models' => $models], $store);
        $composition = new AgentComposition($runtime, $store);
        $resources = new AgentManagedResources($store);
        $client = new ManagedAgentsClient(new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
            'data' => array_map(static fn (string $id): array => ['id' => $id, 'latest_version_id' => 'v_' . $id], AgentBase::SKILLS),
        ]))), 'test');
        $storage = new PrivateStorage(new LocalFilesystemAdapter(sys_get_temp_dir()));
        $base = new AgentBase($composition, $resources, new AgentSkills($store, $resources, $client, $storage), $runtime);

        self::assertSame(
            ['environment', 'terminal', 'helpers', 'advisor', 'skill_docx', 'skill_xlsx', 'skill_pptx', 'skill_pdf'],
            $base->missing(),
        );

        $base->complete($admin);
        self::assertSame([], $base->missing());
        $set = $runtime->get('client_base')[Provider::ANTHROPIC];
        $base->complete($admin);
        self::assertSame($set, $runtime->get('client_base')[Provider::ANTHROPIC], 'a second press adds nothing twice');

        foreach (array_keys($models) as $model) {
            $own = $composition->suited($model, $set);
            $profile = $composition->compileAdministrative($model, $own['resources'], $own['environment']);
            self::assertSame($models[$model]['native_tools'], $profile['native_tools'], $model . ' keeps its own terminal');
            self::assertSame(AgentBase::SKILLS, array_column($profile['anthropic']['skills'], 'skill_id'));
            self::assertEqualsCanonicalizing(['self', 'advisor'], array_column($profile['anthropic']['agents'], 'type'));
        }

        // Something of it switched off since: said again.
        $runtime->configure('client_base', [Provider::ANTHROPIC => ['environment' => $set['environment'],
            'resources' => ['managed:gone', ...$set['resources']]]], (string) $admin->getId());
        self::assertSame(['unavailable'], $base->missing());
        $base->complete($admin);
        self::assertSame([], $base->missing());

        if ($previous === null) {
            unset($_ENV['INTERNAL_KNOWLEDGE_MODELS']);
        } else {
            $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = $previous;
        }
    }

    private static function profile(bool $isOnTheWeb): array
    {
        return ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => '', 'tools' => [],
            'environment' => ['type' => 'anthropic_hosted'],
            'native_tools' => [['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => true],
                'configs' => [['name' => 'web_search', 'enabled' => $isOnTheWeb]]]],
            'anthropic' => ['agents' => [], 'skills' => []],
            'credits' => array_fill_keys(['input', 'cached_input', 'output', 'cache_write_5m', 'cache_write_1h',
                'runtime_second', 'web_search', 'credits_per_usd'], 1)];
    }
}
