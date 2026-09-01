<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap/autoload.php';

if (!function_exists('__')) {
    function __(string $original, ...$args): string
    {
        return $args === [] ? $original : sprintf($original, ...$args);
    }
}

if (!function_exists('p__')) {
    function p__(string $context, string $original, ...$args): string
    {
        return __($original, ...$args);
    }
}

if (class_exists(\Application::class) && class_exists(\Easy\Container\Container::class)) {
    $container = new \Easy\Container\Container();
    $container->set(
        \Billing\Infrastructure\Currency\ExchangeInterface::class,
        new class implements \Billing\Infrastructure\Currency\ExchangeInterface {
            public function convert(
                \Billing\Domain\ValueObjects\Price|\Affiliate\Domain\ValueObjects\Amount $amount,
                \Shared\Domain\ValueObjects\CurrencyCode|string $from,
                \Shared\Domain\ValueObjects\CurrencyCode|string $to
            ): \Billing\Domain\ValueObjects\Price|\Affiliate\Domain\ValueObjects\Amount {
                return $amount;
            }
        }
    );
    new \Application($container, true);
}

$supportDir = __DIR__ . '/Support';
if (is_dir($supportDir)) {
    foreach (glob($supportDir . '/*.php') ?: [] as $file) {
        require_once $file;
    }
}
