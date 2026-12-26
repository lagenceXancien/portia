<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\Entities\MessageEntity;
use DateTimeImmutable;
use DateTimeZone;

/** The time where the person is. The server's is UTC: « tonight » and « tomorrow » would be wrong with it. */
final class LocalTime
{
    /** What the page sends with every call; kept on the message, then on the work it starts. */
    public const HEADER = 'X-Timezone';
    public const META = 'timezone';

    /** The name of a time zone that exists, or null. */
    public static function zone(mixed $name): ?string
    {
        return is_string($name)
            && in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? $name : null;
    }

    public static function sentence(?MessageEntity $message): string
    {
        $zone = self::zone($message?->getMeta(self::META)) ?? 'UTC';

        return sprintf(
            'It is %s where the person is (%s). « Today », « tomorrow », « tonight » and « latest » count from there: '
            . 'this date is right, whatever your memory or a web page says.',
            (new DateTimeImmutable('now', new DateTimeZone($zone)))->format('l j F Y, H:i'),
            $zone,
        );
    }
}
