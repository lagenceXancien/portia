<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchSourceEntity;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceKind;
use Watch\Domain\ValueObjects\WatchSourceProfile;

final class WatchSourceFactory
{
    public function url(
        WatchEntity $watch,
        string $value,
        float $reliability = 0.5,
    ): WatchSourceEntity {
        return new WatchSourceEntity(
            $watch,
            WatchSourceKind::URL,
            $value,
            new WatchSourceProfile($reliability),
        );
    }

    public function primaryUrl(
        WatchEntity $watch,
        string $value,
        float $reliability = 0.5,
    ): WatchSourceEntity {
        return new WatchSourceEntity(
            $watch,
            WatchSourceKind::URL,
            $value,
            new WatchSourceProfile($reliability, WatchSourceAuthority::PRIMARY),
        );
    }

    public function query(WatchEntity $watch, string $value): WatchSourceEntity
    {
        return new WatchSourceEntity(
            $watch,
            WatchSourceKind::QUERY,
            $value,
        );
    }
}
