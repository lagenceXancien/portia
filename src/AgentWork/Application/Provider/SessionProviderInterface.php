<?php
declare(strict_types=1);
namespace AgentWork\Application\Provider;
/** A provider owns remote transport; business authorization remains in Avatawork. */
interface SessionProviderInterface
{
    public function provider(): string;
    public function session(string $id): array;
    public function stopped(string $id): bool;
    public function interrupt(string $id, string $key): void;
    public function deleteSession(string $id): void;
    public function files(string $session): iterable;
    /** @return resource */
    public function downloadArtifact(string $session, string $id);
    /** @param resource $stream */
    public function upload($stream, string $name): array;
    public function uploadedFiles(): iterable;
    public function deleteFile(string $id): void;
}
