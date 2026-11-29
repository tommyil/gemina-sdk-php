<?php

declare(strict_types=1);

namespace Gemina\Sdk;

use Gemina\Sdk\Model\DocumentProcessingResultOutDTO;

/**
 * Thrown when document processing reaches the terminal "failed" status.
 *
 * The full result is attached; its errors list has the details (each entry's
 * error_code and description), `$e->getResult()->getErrors()`, and
 * `$e->getResult()->getMeta()->getCorrelationId()` the request's id when the
 * API sent one.
 */
class GeminaProcessingException extends GeminaException
{
    /**
     * @param ?int    $httpStatus   the status of the HTTP response the result was read from
     * @param ?string $responseBody that response's body, exactly as received
     */
    public function __construct(
        private readonly DocumentProcessingResultOutDTO $result,
        ?string $message = null,
        ?int $httpStatus = null,
        ?string $responseBody = null,
        ?\Throwable $previous = null,
    ) {
        if ($message === null) {
            $message = 'Document processing failed';
            $errors = $result->getErrors();
            if (!empty($errors)) {
                $encoded = json_encode($errors);
                if (is_string($encoded)) {
                    if (mb_strlen($encoded) > 500) {
                        $encoded = mb_substr($encoded, 0, 500) . '…';
                    }
                    $message .= ': ' . $encoded;
                }
            }
        }

        parent::__construct($message, 0, $previous, $httpStatus, $responseBody);
    }

    public function getResult(): DocumentProcessingResultOutDTO
    {
        return $this->result;
    }
}
