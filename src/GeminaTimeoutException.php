<?php

declare(strict_types=1);

namespace Gemina\Sdk;

use Gemina\Sdk\Model\DocumentProcessingResultOutDTO;

/**
 * Thrown when the polling deadline (timeoutSeconds) of processDocument(),
 * addExtractionsAndWait() or waitForProcessingResult() is exceeded before a
 * terminal status.
 *
 * Carries the correlation ID and the last seen (non-terminal) result. The
 * request is still running server-side: keep waiting with
 * `$client->waitForProcessingResult($e->getCorrelationId())`.
 */
class GeminaTimeoutException extends GeminaException
{
    public function __construct(
        private readonly string $correlationId,
        private readonly ?DocumentProcessingResultOutDTO $lastResult = null,
        ?string $message = null,
    ) {
        parent::__construct(
            $message ?? sprintf(
                'Timed out waiting for document processing to finish (correlationId: %s). The request is still running server-side; resume with waitForProcessingResult() and this correlation ID.',
                $correlationId,
            ),
        );
    }

    public function getCorrelationId(): string
    {
        return $this->correlationId;
    }

    public function getLastResult(): ?DocumentProcessingResultOutDTO
    {
        return $this->lastResult;
    }
}
