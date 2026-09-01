<?php

declare(strict_types=1);

namespace Plugin\Infrastructure;

use DateTime;
use Plugin\Domain\Context;
use Plugin\Domain\ValueObjects\PluginHealth;
use Shared\Infrastructure\FileSystem\FileSystemInterface;
use Throwable;

class PluginHealthStore
{
    private const FILE_PATH = 'var/plugin-health.json';

    /** @var array<string,PluginHealth> */
    private array $data;

    public function __construct(private FileSystemInterface $fs)
    {
        $this->data = [];

        try {
            $raw = json_decode($this->fs->read(self::FILE_PATH), true) ?? [];

            foreach ($raw as $name => $record) {
                if (!is_array($record)) {
                    continue;
                }

                $health = $this->hydrate($record);

                if ($health !== null) {
                    $this->data[(string) $name] = $health;
                }
            }
        } catch (Throwable) {
            $this->data = [];
        }
    }

    // public function isFailed(string $name): bool
    // {
    //     return isset($this->data[$name]) && $this->data[$name]->status === 'failed';
    // }

    public function getRecord(Context $context): ?PluginHealth
    {
        return $this->data[$context->name->value] ?? null;
    }

    public function markFailed(
        Context $context,
        array $error,
        string $appVersion
    ): void {
        $name = $context->name->value;

        $this->data[$name] = new PluginHealth(
            name: $name,
            error: (string) ($error['message'] ?? ''),
            file: (string) ($error['file'] ?? ''),
            line: (int) ($error['line'] ?? 0),
            appVersion: $appVersion,
            updatedAt: (new DateTime())->format(DateTime::ATOM),
        );

        $this->persist();
    }

    public function clear(Context $context): void
    {
        $name = $context->name->value;

        if (!isset($this->data[$name])) {
            return;
        }

        unset($this->data[$name]);

        $this->persist();
    }

    private function hydrate(array $record): PluginHealth
    {
        return new PluginHealth(
            name: (string) ($record['name'] ?? ''),
            error: (string) ($record['error'] ?? ''),
            file: (string) ($record['file'] ?? ''),
            line: (int) ($record['line'] ?? 0),
            appVersion: (string) ($record['app_version'] ?? ''),
            updatedAt: (string) ($record['updated_at'] ?? ''),
        );
    }

    private function persist(): void
    {
        $this->fs->write(
            self::FILE_PATH,
            json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }
}
