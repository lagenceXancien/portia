<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

interface DnsResolverInterface
{
    /** @return list<string> */
    public function resolve(string $host): array;
}
