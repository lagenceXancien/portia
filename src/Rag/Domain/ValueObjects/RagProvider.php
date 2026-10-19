<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagProvider: string
{
    case PINECONE = 'pinecone';
}
