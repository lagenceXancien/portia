<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

final readonly class CryptographicPineconeJitter implements PineconeJitterInterface
{
    public function milliseconds(int $maximum): int
    {
        return $maximum <= 0 ? 0 : random_int(0, $maximum);
    }
}
