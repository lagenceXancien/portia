<?php

declare(strict_types=1);

namespace Presentation\Services;

use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Psr\SimpleCache\CacheInterface;
use Ramsey\Uuid\Uuid;

/**
 * Where a job finished after its response (AfterResponse) leaves its outcome
 * for the page that waits for it (04/12): pending, done with the id of what
 * it made, or failed with the error the page would have had.
 */
final class BackgroundJobs
{
    private const TTL = 86400;
    /** PHP stops a request after 15 min: a job still pending past 20 died with it. */
    private const STALE_AFTER = 1200;
    private const UNEXPECTED = 'An unexpected error occurred! Please try again later!';

    public function __construct(private CacheInterface $cache)
    {
    }

    public function start(string $kind, string $userId): string
    {
        $jobId = Uuid::uuid4()->toString();
        $this->put($jobId, ['kind' => $kind, 'user' => $userId, 'status' => 'pending', 'at' => time()]);

        return $jobId;
    }

    public function done(string $jobId, string $resultId): void
    {
        $this->update($jobId, ['status' => 'done', 'result' => $resultId]);
    }

    public function fail(string $jobId, HttpException $error): void
    {
        $this->update($jobId, [
            'status' => 'failed',
            'message' => $error->getMessage(),
            'http' => $error->statusCode,
            'param' => $error->param,
            'code' => $error->errorCode,
        ]);
    }

    /**
     * Null when the job is unknown or another user's.
     *
     * @return null|array{status:string,result?:string}
     * @throws HttpException when the job failed or died
     */
    public function read(string $jobId, string $kind, string $userId): ?array
    {
        $job = $this->cache->get($this->key($jobId));
        if (!is_array($job) || ($job['kind'] ?? null) !== $kind || ($job['user'] ?? null) !== $userId) {
            return null;
        }

        if ($job['status'] === 'pending' && $job['at'] < time() - self::STALE_AFTER) {
            throw new HttpException(self::UNEXPECTED, StatusCode::INTERNAL_SERVER_ERROR);
        }

        if ($job['status'] === 'failed') {
            throw new HttpException(
                $job['message'],
                $job['http'],
                $job['param'],
                errorCode: $job['code'],
            );
        }

        return $job;
    }

    public function unexpected(): HttpException
    {
        return new HttpException(self::UNEXPECTED, StatusCode::INTERNAL_SERVER_ERROR);
    }

    /** @param array<string,mixed> $changes */
    private function update(string $jobId, array $changes): void
    {
        $job = $this->cache->get($this->key($jobId));
        if (is_array($job)) {
            $this->put($jobId, [...$job, ...$changes]);
        }
    }

    /** @param array<string,mixed> $job */
    private function put(string $jobId, array $job): void
    {
        $this->cache->set($this->key($jobId), $job, self::TTL);
    }

    private function key(string $jobId): string
    {
        return 'background_job.' . $jobId;
    }
}
