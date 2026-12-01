<?php

declare(strict_types=1);

namespace Gemina\Sdk;

use Gemina\Sdk\Model\QueryMetaDTO;

/**
 * Thrown by GeminaClient::waitForIndexingReady() when a document's retrieval
 * scope (its externalId, with an endUserId or a session token pinned to one)
 * does not become searchable: getReason() says why, getLastMeta() holds the
 * query meta it was raised for.
 */
class GeminaIndexingException extends GeminaException
{
    /**
     * @param string $reason unavailable|no_state|unknown_state|timeout
     */
    public function __construct(
        private readonly string $reason,
        string $message,
        private readonly string $externalId,
        private readonly ?string $endUserId = null,
        private readonly ?QueryMetaDTO $lastMeta = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Why the wait ended: unavailable, no_state, unknown_state or timeout,
     * the constants of GeminaIndexingReason.
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /** The externalId whose scope was queried. */
    public function getExternalId(): string
    {
        return $this->externalId;
    }

    /** The endUserId that was passed; null when the scope came from a pinned session token. */
    public function getEndUserId(): ?string
    {
        return $this->endUserId;
    }

    /**
     * The query meta the error was raised for; for a timeout the last one
     * polled, or null when no query succeeded.
     */
    public function getLastMeta(): ?QueryMetaDTO
    {
        return $this->lastMeta;
    }
}
