#!/usr/bin/env php
<?php

declare(strict_types=1);

use Doctrine\ORM\EntityManagerInterface;
use Option\Application\Commands\SaveOptionCommand;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Domain\ValueObjects\Key;
use Option\Infrastructure\Security\OptionStorageCodec;
use Shared\Infrastructure\CommandBus\Dispatcher;

const PREVIEW_ROOT = '/home/u667597667/domains/preview.avatawork.com';
const PREVIEW_DOMAIN = 'preview.avatawork.com';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "ERREUR: ce script est reserve au deploiement CLI.\n");
    exit(1);
}

$applicationRoot = realpath(dirname(__DIR__));
if ($applicationRoot !== PREVIEW_ROOT) {
    fwrite(STDERR, "ERREUR: l'identite preview ne peut etre configuree que dans la racine de preversion.\n");
    exit(1);
}

$expectedDatabase = $argv[1] ?? '';
if (preg_match('/\Au[0-9]+_[A-Za-z0-9_]+\z/', $expectedDatabase) !== 1) {
    fwrite(STDERR, "ERREUR: le nom de base de preversion attendu est invalide.\n");
    exit(1);
}

/** @var Psr\Container\ContainerInterface $container */
$container = include $applicationRoot . '/bootstrap/app.php';

/** @var EntityManagerInterface $entityManager */
$entityManager = $container->get(EntityManagerInterface::class);
$actualDatabase = $entityManager->getConnection()->fetchOne('SELECT DATABASE()');
if (!is_string($actualDatabase) || !hash_equals($expectedDatabase, $actualDatabase)) {
    fwrite(STDERR, "ERREUR: la connexion ne cible pas la base de preversion attendue.\n");
    exit(1);
}

/** @var Dispatcher $dispatcher */
$dispatcher = $container->get(Dispatcher::class);
$dispatcher->dispatch(new SaveOptionCommand(
    'site',
    json_encode(
        ['domain' => PREVIEW_DOMAIN, 'is_secure' => true],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
    ),
));
$entityManager->flush();
$entityManager->clear();

/** @var OptionRepositoryInterface $repository */
$repository = $container->get(OptionRepositoryInterface::class);
/** @var OptionStorageCodec $codec */
$codec = $container->get(OptionStorageCodec::class);
$site = $repository->ofKey(new Key('site'));
$decoded = json_decode(
    (string) $codec->decode($site->getKey(), $site->getValue())->value,
    true,
    512,
    JSON_THROW_ON_ERROR,
);

if (
    !is_array($decoded)
    || ($decoded['domain'] ?? null) !== PREVIEW_DOMAIN
    || ($decoded['is_secure'] ?? null) !== true
) {
    fwrite(STDERR, "ERREUR: l'identite de preversion n'a pas ete enregistree.\n");
    exit(1);
}

fwrite(STDOUT, '[IDENTITE_PREVERSION_OK] https://' . PREVIEW_DOMAIN . "\n");
