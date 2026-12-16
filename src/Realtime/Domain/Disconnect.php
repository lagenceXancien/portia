<?php

declare(strict_types=1);

namespace Realtime\Domain;

/**
 * Why the event server closes a connection. The range of the code tells the subscriber what to do next;
 * the name of the case, in lowercase, is the reason it reads.
 */
enum Disconnect: int
{
    /** 4000 to 4499: come back later, with the same credentials. */
    case Unavailable = 4001;

    /** 4500 to 4999: do not come back with these credentials. */
    case Refused = 4501;
}
