<?php

declare(strict_types=1);

namespace Progression\Application\Services;

final class CoachRuntimeAssistantResult
{
    public const SUCCESS = 'success';
    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';
    public const INVALID_CONTRACT = 'invalid_contract';
    public const QUALITY_REJECTED = 'quality_rejected';
    public const COACH_RUNTIME_MISSING = 'coach_runtime_missing';
    public const COACH_RUNTIME_DISABLED = 'coach_runtime_disabled';

    /**
     * @param null|array<string,mixed> $payload
     */
    private function __construct(
        private string $status,
        private ?array $payload = null,
        private ?string $content = null,
        private ?string $message = null,
        private ?string $conversationId = null,
    ) {
    }

    /**
     * @param array<string,mixed> $payload
     */
    public static function success(array $payload, string $content, ?string $conversationId = null): self
    {
        return new self(self::SUCCESS, $payload, $content, null, $conversationId);
    }

    public static function text(string $content, ?string $conversationId = null): self
    {
        return new self(self::SUCCESS, ['text' => $content], $content, null, $conversationId);
    }

    public static function failure(
        string $status,
        ?string $message = null,
        ?string $content = null,
        ?string $conversationId = null
    ): self
    {
        return new self($status, null, $content, $message, $conversationId);
    }

    public function isSuccess(): bool
    {
        return $this->status === self::SUCCESS;
    }

    public function status(): string
    {
        return $this->status;
    }

    /**
     * @return null|array<string,mixed>
     */
    public function payload(): ?array
    {
        return $this->payload;
    }

    public function content(): ?string
    {
        return $this->content;
    }

    public function message(): ?string
    {
        return $this->message;
    }

    public function conversationId(): ?string
    {
        return $this->conversationId;
    }
}
