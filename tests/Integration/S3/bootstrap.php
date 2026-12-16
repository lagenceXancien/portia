<?php

/**
 * Bootstrap of the object storage integration suite (US-075): the real
 * application container with STORAGE_DRIVER=s3, the bucket created when it
 * is missing, and a SQLite database in memory built from the entity mapping.
 */

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Shared\Infrastructure\FileSystem\ObjectStorage\BucketInspector;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;
use Tests\Integration\S3\ObjectStorageTestCase;

$root = dirname(__DIR__, 3);

$container = require $root . '/bootstrap/app.php';

foreach (glob($root . '/tests/Support/*.php') ?: [] as $file) {
    require_once $file;
}

require_once __DIR__ . '/ObjectStorageTestCase.php';

$configuration = $container->get(ObjectStorageConfiguration::class);
(new BucketInspector($configuration, new S3ClientFactory()))->createBucket();

$entityManager = $container->get(EntityManagerInterface::class);
(new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

ObjectStorageTestCase::useContainer($container);
