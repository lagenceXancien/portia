<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http;

use Psr\Log\LoggerInterface;
use Throwable;
use Workspace\Infrastructure\Security\ByokKeyContext;

/**
 * Work that goes on once the response has left (04/12): a front proxy such
 * as Cloudflare hangs up after 100 s, so a long job answers at once and ends
 * here, after public/index.php has emitted the response.
 *
 * The workspace's own AI keys are cleared when the request ends: they are
 * taken when the work is deferred and handed back to it while it runs.
 * Without PHP-FPM (php -S, mod_php) the page simply waits for the end, as
 * before.
 */
final class AfterResponse
{
    /** @var list<array{callable,array<string,string>}> */
    private array $tasks = [];

    public function __construct(
        private ByokKeyContext $keys,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function defer(callable $task): void
    {
        $this->tasks[] = [$task, $this->keys->snapshot()];
    }

    public function run(): void
    {
        if ($this->tasks === []) {
            return;
        }

        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $tasks = $this->tasks;
        $this->tasks = [];
        foreach ($tasks as [$task, $keys]) {
            $this->keys->restore($keys);

            try {
                $task();
            } catch (Throwable $error) {
                $this->logger?->error('Deferred work failed', ['exception' => $error]);
            } finally {
                $this->keys->clear();
            }
        }
    }
}
