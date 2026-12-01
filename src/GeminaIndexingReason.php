<?php

declare(strict_types=1);

namespace Gemina\Sdk;

/**
 * The values of GeminaIndexingException::getReason().
 */
final class GeminaIndexingReason
{
    /** The scope's indexingState is "unavailable": it will not become searchable. */
    public const UNAVAILABLE = 'unavailable';

    /** The query reported no indexingState: it had no end user, from the endUserId argument or a pinned session token. */
    public const NO_STATE = 'no_state';

    /** The query reported an indexingState this SDK does not know. */
    public const UNKNOWN_STATE = 'unknown_state';

    /** The deadline passed while the scope was still preparing. */
    public const TIMEOUT = 'timeout';

    private function __construct()
    {
    }
}
