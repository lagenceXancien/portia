<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Application\Services\Context\LocalTime;
use DateTimeImmutable;
use DateTimeZone;

/**
 * « Rappelle-moi demain à 9 h » (lot 6, 25/12): a line kept until its hour, asked of an Agent or of the Chat. No work
 * starts and nothing is spent; ReminderNotices says it when the time comes.
 */
final class AgentReminders
{
    public const KIND = 'reminder';
    public const REPEATS = ['day', 'weekdays', 'week', 'month'];
    private const PENDING = 100;

    public function __construct(private MissionStore $store)
    {
    }

    /**
     * @param array{text?:mixed,at?:mixed,repeat?:mixed} $input
     * @param array{conversation_id?:?string,agent?:?string} $from where it was asked
     */
    public function plan(string $workspace, string $person, array $input, mixed $zone, array $from, string $key): array
    {
        $text = trim((string) ($input['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 500) {
            throw new MissionException('reminder_text_required', 422);
        }
        $timezone = LocalTime::zone($zone) ?? 'UTC';
        $at = self::moment((string) ($input['at'] ?? ''), $timezone);
        $repeat = (string) ($input['repeat'] ?? '');
        if ($repeat !== '' && !in_array($repeat, self::REPEATS, true)) {
            throw new MissionException('invalid_schedule_interval', 422);
        }
        if (count($this->of($workspace, $person)) >= self::PENDING) {
            throw new MissionException('reminder_limit_reached', 409);
        }
        $rhythm = $repeat === '' ? [] : AgentSchedules::rhythm($repeat, $at);
        $row = $this->store->create(self::KIND, $workspace, $person, $person . ':' . $key, [
            'text' => $text, 'timezone' => $timezone, 'repeat' => $repeat ?: null,
            'wall_time' => $at->format('H:i:s'), 'interval_seconds' => $rhythm[0] ?? 86400,
            'month' => $rhythm[1] ?? null, 'days' => $rhythm[2]['days'] ?? null,
        ] + array_filter($from), status: 'draft');
        // « Draft » until its hour is written: the clock would ring a reminder that has none.
        if ($row['status'] === 'draft') {
            $row['status'] = 'pending';
            $row['next_at'] = $at->getTimestamp();
            $row = $this->store->save($row);
        }

        return self::present($row);
    }

    public function cancel(string $workspace, string $person, string $id): array
    {
        $row = $this->store->get($id, $workspace);
        if ($row['kind'] !== self::KIND || $row['owner_id'] !== $person) {
            throw new MissionException('reminder_not_found', 404);
        }
        if ($row['status'] === 'pending') {
            $row['status'] = 'cancelled';
            $row = $this->store->save($row);
        }

        return self::present($row);
    }

    /** @return list<array<string,mixed>> those still to come, the next one first */
    public function of(string $workspace, string $person): array
    {
        $coming = [];
        foreach ($this->store->all(self::KIND, $workspace) as $row) {
            if ($row['owner_id'] === $person && $row['status'] === 'pending') {
                $coming[] = self::present($row);
            }
        }
        usort($coming, static fn (array $one, array $other): int => $one['next_at'] <=> $other['next_at']);

        return $coming;
    }

    /** The next time a repeated one is due, null when it was said once and for all. */
    public static function following(array $row): ?int
    {
        $kept = $row['payload'];
        if (($kept['repeat'] ?? null) === null) {
            return null;
        }
        $next = (int) $row['next_at'];
        // What a stopped server missed is said once, not once per missed day.
        while ($next <= time()) {
            $next = MissionSchedule::next(
                $next,
                (int) $kept['interval_seconds'],
                $kept['timezone'],
                $kept['wall_time'],
                $kept['days'],
                $kept['month'],
            );
        }

        return $next;
    }

    private static function moment(string $written, string $timezone): DateTimeImmutable
    {
        $minute = (string) preg_replace('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2})(?::\d{2}(?:\.\d+)?)?$/D', '$1', $written);
        $zone = new DateTimeZone($timezone);
        $at = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $minute, $zone);
        if ($at === false || $at->format('Y-m-d\TH:i') !== $minute) {
            throw new MissionException('invalid_reminder_time', 422);
        }
        if ($at->getTimestamp() <= time() || $at->getTimestamp() > time() + 2 * 365 * 86400) {
            $now = (new DateTimeImmutable('now', $zone))->format('Y-m-d H:i');
            throw new MissionException('reminder_time_passed', 422, 'Il est ' . $now . ' (' . $timezone . ').');
        }

        return $at;
    }

    public static function present(array $row): array
    {
        $kept = $row['payload'];
        $when = (new DateTimeImmutable('@' . $row['next_at']))->setTimezone(new DateTimeZone($kept['timezone']));

        return [
            'id' => $row['id'], 'status' => $row['status'], 'text' => $kept['text'], 'next_at' => $row['next_at'],
            'when' => $when->format('Y-m-d\TH:i'), 'timezone' => $kept['timezone'], 'repeat' => $kept['repeat'] ?? null,
            'agent' => $kept['agent'] ?? null, 'conversation_id' => $kept['conversation_id'] ?? null,
        ];
    }
}
