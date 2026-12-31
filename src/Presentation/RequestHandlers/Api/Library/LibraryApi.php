<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

/**
 * The common path of the library's routes, nothing else.
 *
 * @SuppressWarnings(PHPMD.NumberOfChildren) one class per route: the count follows the API, not a hierarchy
 */
#[Path('/library/[images|videos|documents|transcriptions|speeches|conversations|isolated-voices|classifications|compositions|memories|artifacts:type]?')]
abstract class LibraryApi extends Api {}
