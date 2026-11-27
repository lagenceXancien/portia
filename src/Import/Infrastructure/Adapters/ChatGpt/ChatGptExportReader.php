<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Reads one conversation exported from ChatGPT by the ChatVault browser
 * extension (schema chatvault-export/v1, one JSON file per conversation,
 * images next to it in assets/) and cleans it: broken citation markers are
 * removed, technical tool messages are dropped unless they carry a file,
 * and the first message kept is always the user's, so that the chain of
 * messages can be rebuilt.
 */
final class ChatGptExportReader
{
    public const SCHEMA = 'chatvault-export/v1';

    /** Name of the import source, as the import job and its adapter know it. */
    public const SOURCE = 'chatgpt';

    /** A citation block of the ChatGPT web app, kept by the export as private-use characters. */
    private const CITATION = '/\x{E200}.*?\x{E201}/su';

    private const PRIVATE_USE = '/[\x{E000}-\x{F8FF}]/u';

    /** Citation marker of the file search tool, for example 【4†source】. */
    private const SOURCE_MARKER = '/【[^】]*†[^】]*】/u';

    private ChatGptAttachmentReader $attachments;

    public function __construct(?ChatGptAttachmentReader $attachments = null)
    {
        $this->attachments = $attachments ?? new ChatGptAttachmentReader();
    }

    /** Whether the file is a conversation export this reader understands. */
    public function supports(string $path): bool
    {
        return $this->decode($path) !== null;
    }

    /**
     * @throws InvalidArgumentException when the file is not a usable export
     */
    public function read(string $path): ImportedConversation
    {
        $data = $this->decode($path);
        if ($data === null) {
            throw new InvalidArgumentException('Not a ChatGPT conversation export: ' . $path);
        }
        $exportedAt = $this->date($data['exportedAt'] ?? null);
        $fallback = $exportedAt ?? new DateTimeImmutable();
        [$messages, $dropped] = $this->messages($data['messages'], dirname($path), $fallback);
        if ($messages === []) {
            throw new InvalidArgumentException('The export holds no message that can be imported: ' . $path);
        }
        $title = trim((string) ($data['title'] ?? ''));
        $url = isset($data['url']) && is_string($data['url']) ? $data['url'] : null;

        return new ImportedConversation(
            $this->originalId($url, $title, $messages[0]),
            $title,
            $url,
            $exportedAt,
            $messages,
            $dropped,
        );
    }

    /** @return array<string, mixed>|null */
    private function decode(string $path): ?array
    {
        if (!is_file($path) || !str_ends_with(strtolower($path), '.json')) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || ($data['schema'] ?? null) !== self::SCHEMA || !is_array($data['messages'] ?? null)) {
            return null;
        }

        return $data;
    }

    /**
     * @param list<mixed> $raw
     * @return array{0: list<ImportedMessage>, 1: int} Messages kept, messages dropped
     */
    private function messages(array $raw, string $directory, DateTimeImmutable $fallback): array
    {
        $messages = [];
        $dropped = 0;
        $previous = $fallback;
        foreach ($raw as $item) {
            $message = is_array($item) ? $this->message($item, $directory, $previous) : null;
            if ($message === null || ($messages === [] && $message->role !== ImportedMessage::USER)) {
                $dropped++;
                continue;
            }
            $previous = $message->sentAt;
            $messages[] = $message;
        }

        return [$messages, $dropped];
    }

    /** @param array<string, mixed> $raw */
    private function message(array $raw, string $directory, DateTimeImmutable $previous): ?ImportedMessage
    {
        $role = (string) ($raw['role'] ?? '');
        $attachments = $this->attachments->read($raw['attachments'] ?? [], $directory);
        $files = array_filter(
            $attachments,
            static fn (ImportedAttachment $attachment): bool => $attachment->kind !== ImportedAttachment::LINK,
        );
        // A tool message is machinery; only a file it produced is worth keeping, as the assistant's.
        $text = $role === 'tool' ? '' : $this->clean((string) ($raw['markdown'] ?? $raw['text'] ?? ''));
        if ($role === 'tool' && $files !== []) {
            $role = ImportedMessage::ASSISTANT;
        }
        if (!in_array($role, [ImportedMessage::USER, ImportedMessage::ASSISTANT], true)) {
            return null;
        }
        if ($text === '' && $files === []) {
            return null;
        }

        return new ImportedMessage(
            $role,
            $this->attachments->describe($text, $attachments),
            $this->date($raw['timestamp'] ?? null) ?? $previous,
            $attachments,
        );
    }

    private function clean(string $text): string
    {
        $text = (string) preg_replace(self::CITATION, '', $text);
        $text = (string) preg_replace(self::PRIVATE_USE, '', $text);
        $text = (string) preg_replace(self::SOURCE_MARKER, '', $text);
        $text = str_replace("\r\n", "\n", $text);
        $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function originalId(?string $url, string $title, ImportedMessage $first): string
    {
        if ($url !== null && preg_match('#/c/([0-9a-f-]{8,})#i', $url, $match) === 1) {
            return strtolower($match[1]);
        }

        return sha1($title . '|' . $first->sentAt->format(DATE_ATOM) . '|' . $first->text);
    }
}
