<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Application\Services\AdaptiveRemediationService;
use Progression\Application\Services\CoachRuntimeAssistantAdapter;
use Progression\Application\Services\CoachRoleplayService;
use Progression\Application\Services\LearningSessionGenerator;
use Progression\Application\Services\MemoryCardService;
use Progression\Application\Services\PedagogicalPlanner;
use Psr\Container\ContainerInterface;
use ReflectionProperty;

final class ProgressionContainerWiringTest extends TestCase
{
    public function testApplicationContainerInjectsRuntimeAssistantIntoCoachAiServices(): void
    {
        $container = $this->applicationContainer();

        $planner = $container->get(PedagogicalPlanner::class);
        $sessionGenerator = $container->get(LearningSessionGenerator::class);
        $activityEvaluator = $container->get(ActivityEvaluator::class);
        $remediationService = $container->get(AdaptiveRemediationService::class);
        $memoryCardService = $container->get(MemoryCardService::class);
        $roleplayService = $container->get(CoachRoleplayService::class);

        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($planner, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($sessionGenerator, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($activityEvaluator, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($remediationService, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($memoryCardService, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($roleplayService, 'runtimeAdapter')
        );
    }

    private function applicationContainer(): ContainerInterface
    {
        /** @var ContainerInterface $container */
        $container = require dirname(__DIR__, 3) . '/bootstrap/app.php';

        return $container;
    }

    private function property(object $object, string $property): mixed
    {
        $reflection = new ReflectionProperty($object, $property);
        $reflection->setAccessible(true);

        return $reflection->getValue($object);
    }
}
