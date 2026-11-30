<?php

declare(strict_types=1);

namespace Gemina\Sdk;

/**
 * Base exception for all hand-written SDK errors.
 *
 * Transport/HTTP errors raised by the generated client
 * (\Gemina\Sdk\ApiException) pass through unwrapped.
 */
class GeminaException extends \RuntimeException
{
    /**
     * @param ?int    $httpStatus   the status of the HTTP response this error
     *                              was raised for, when the helper read one
     * @param ?string $responseBody that response's body, exactly as received
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        private readonly ?int $httpStatus = null,
        private readonly ?string $responseBody = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The HTTP status of the response this error was raised for, when the
     * helper read one (submitDocument()'s processing and malformed-response
     * errors); null otherwise.
     */
    public function getHttpStatus(): ?int
    {
        // `?? null`: an exception serialized by 0.17.2, which had no such
        // property, unserializes without running the constructor.
        return $this->httpStatus ?? null;
    }

    /** That response's body, exactly as received; null when getHttpStatus() is. */
    public function getResponseBody(): ?string
    {
        return $this->responseBody ?? null;
    }
}
