<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use Presentation\Services\PortiaApi;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * How a change an Agent made in Portia is taken back: what it created leaves, what it changed gets its former values.
 * Everything goes through Portia's own door, with the rights the person has when they take it back.
 */
final class PortiaUndo
{
    /** Where a thing created at an address is found afterwards. A text or a file corrected has its versions instead. */
    private const MADE = [
        '#^/api/work-folders$#D' => '/api/work-folders/',
        '#^(/api/work-folders/[^/]+/(?:items|links))$#D' => '$1/',
        '#^/api/work-folders/[^/]+/tasks$#D' => '/api/work-folder-tasks/',
        '#^/api/editor/documents$#D' => '/api/library/',
    ];

    /** Beyond, a text: its versions keep it, not the record of an action. */
    private const MAX_KEPT = 20_000;

    public function __construct(private PortiaApi $portia)
    {
    }

    /**
     * What stands at the address before the change: only where fields are replaced one by one.
     *
     * @return array<string,mixed>
     */
    public function before(string $method, string $path, WorkspaceEntity $workspace, UserEntity $user): array
    {
        return in_array($method, ['PATCH', 'PUT'], true) ? $this->read($path, $workspace, $user) : [];
    }

    /**
     * The way back from a change that went through, or null when there is none: a value that cannot be given back as it
     * was read (a list, a text corrected in place) leaves the whole change to the person.
     *
     * @param array<string,mixed> $body
     * @param array<string,mixed> $before
     * @return array{path:string,values?:array<string,mixed>,made?:array<string,mixed>}|null
     */
    public static function wayBack(string $method, string $path, array $body, array $before, mixed $answer): ?array
    {
        $after = self::resource($answer);
        if ($method === 'POST') {
            foreach (self::MADE as $address => $found) {
                if (preg_match($address, $path) === 1 && is_string($after['id'] ?? null)) {
                    return ['path' => preg_replace($address, $found, $path) . $after['id']];
                }
            }

            return null;
        }
        $values = array_intersect_key($before, $body);
        $made = array_intersect_key($after, $body);
        $plain = array_filter([...array_values($values), ...array_values($made)], 'is_array') === []
            && strlen((string) json_encode([$values, $made])) <= self::MAX_KEPT;

        return $body !== [] && $plain && count($values) === count($body) && count($made) === count($body)
            ? ['path' => $path, 'values' => $values, 'made' => $made] : null;
    }

    /**
     * @param array{path:string,values?:array<string,mixed>,made?:array<string,mixed>} $back
     * @throws MissionException when someone changed it since, or Portia refuses
     */
    public function run(array $back, WorkspaceEntity $workspace, UserEntity $user): void
    {
        $values = $back['values'] ?? null;
        if ($values !== null) {
            $now = array_intersect_key($this->read($back['path'], $workspace, $user), $values);
            if ($now != $back['made']) {
                throw new MissionException('undo_changed_since', 409);
            }
            // A date is read as a moment and written as a text.
            foreach ($values as $key => $value) {
                $values[$key] = is_int($value) && str_ends_with($key, '_at') ? gmdate(DATE_ATOM, $value) : $value;
            }
        }
        $done = $this->portia->call(
            $values === null ? 'DELETE' : 'PATCH',
            $back['path'],
            [],
            PortiaApi::as($user, $workspace),
            $values,
        );
        if ($done['status'] >= 300) {
            throw new MissionException('undo_refused', 409);
        }
    }

    /** @return array<string,mixed> */
    private function read(string $path, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $answer = $this->portia->get($path, [], PortiaApi::as($user, $workspace));

        return self::resource($answer['body'] ?? null);
    }

    /** @return array<string,mixed> */
    private static function resource(mixed $answer): array
    {
        $read = is_string($answer) ? json_decode($answer, true) : $answer;
        $read = is_array($read) && is_array($read['data'] ?? null) ? $read['data'] : $read;

        return is_array($read) ? $read : [];
    }
}
