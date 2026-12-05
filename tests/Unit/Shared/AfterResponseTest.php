<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Easy\Http\Message\StatusCode;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Services\BackgroundJobs;
use RuntimeException;
use Shared\Infrastructure\Http\AfterResponse;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokKeyContext;

final class AfterResponseTest extends TestCase
{
    public function testDeferredWorkGetsTheWorkspaceKeyBackAndRunsOnce(): void
    {
        $keys = new ByokKeyContext();
        $after = new AfterResponse($keys);
        $seen = [];

        $keys->set(ByokProvider::OpenAI, 'sk-workspace');
        $after->defer(function () use ($keys, &$seen): void {
            $seen[] = $keys->get(ByokProvider::OpenAI);
            throw new RuntimeException('a failing task does not stop the others');
        });
        $after->defer(function () use (&$seen): void {
            $seen[] = 'second';
        });
        // ByokMiddleware clears the keys when the request ends.
        $keys->clear();

        $after->run();
        $after->run();

        self::assertSame(['sk-workspace', 'second'], $seen);
        self::assertNull($keys->get(ByokProvider::OpenAI), 'cleared again after the work');
    }

    public function testAJobIsOnlyReadByItsUserAndReportsItsOutcome(): void
    {
        $jobs = new BackgroundJobs(new Psr16Cache(new ArrayAdapter()));

        $id = $jobs->start('transcription', 'user-1');
        self::assertSame('pending', $jobs->read($id, 'transcription', 'user-1')['status'] ?? null);
        self::assertNull($jobs->read($id, 'transcription', 'user-2'));
        self::assertNull($jobs->read($id, 'other-kind', 'user-1'));

        $jobs->done($id, 'item-9');
        self::assertSame('item-9', $jobs->read($id, 'transcription', 'user-1')['result'] ?? null);

        $failed = $jobs->start('transcription', 'user-1');
        $jobs->fail($failed, new HttpException('Insufficient credits.', StatusCode::FORBIDDEN, errorCode: 'insufficient_credits'));
        try {
            $jobs->read($failed, 'transcription', 'user-1');
            self::fail('a failed job answers with its error');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::FORBIDDEN, $error->statusCode);
            self::assertSame('insufficient_credits', $error->errorCode);
            self::assertSame('Insufficient credits.', $error->getMessage());
        }
    }
}
