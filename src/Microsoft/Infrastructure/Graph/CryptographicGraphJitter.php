<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

final class CryptographicGraphJitter implements GraphJitterInterface
{
    public function milliseconds(int $maximum): int
    {
        return $maximum <= 0 ? 0 : random_int(0, $maximum);
    }
}
