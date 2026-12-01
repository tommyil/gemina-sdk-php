<?php

declare(strict_types=1);

namespace Gemina\Sdk;

use Gemina\Sdk\Api\BillingApi;
use Gemina\Sdk\Api\ChatApi;
use Gemina\Sdk\Api\DocumentApi;
use Gemina\Sdk\Api\FilesApi;
use Gemina\Sdk\Api\FileTagApi;
use Gemina\Sdk\Api\RetrievalApi;
use Gemina\Sdk\Api\SessionsApi;
use Gemina\Sdk\Api\SubscriptionsApi;
use Gemina\Sdk\Api\TemplatesApi;
use Gemina\Sdk\Api\WebhooksApi;
use Gemina\Sdk\Model\AddExtractionsInDTO;
use Gemina\Sdk\Model\DocumentProcessingResultOutDTO;
use Gemina\Sdk\Model\HTTPValidationError;
use Gemina\Sdk\Model\QueryMetaDTO;
use Gemina\Sdk\Model\ResponseStatus;
use Gemina\Sdk\Model\RetrievalFiltersDTO;
use Gemina\Sdk\Model\RetrievalQueryInDTO;
use Gemina\Sdk\Model\RetrievalQueryOutDTO;
use Gemina\Sdk\Model\WebDocumentUploadInDTO;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\MultipartStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Hand-written facade over the generated Gemina API client.
 *
 * - Authenticates with your API key (sent as the X-API-Key header).
 * - Exposes every generated API group via lazy accessors (documents(),
 *   retrieval(), chat(), ...) — the full generated surface, zero wrapping.
 * - Provides processDocument(): submit via the async endpoints, poll with
 *   exponential backoff until terminal, return the typed result; and
 *   submitDocument(): the same submit, returning the accepted result.
 */
class GeminaClient
{
    public const DEFAULT_BASE_URL = 'https://api.gemina.co';

    private const NON_TERMINAL_STATUSES = [
        ResponseStatus::PENDING,
        ResponseStatus::IN_PROCESS,
    ];

    /** The terminal statuses submitDocument() returns; "failed" raises instead. */
    private const SUCCESSFUL_TERMINAL_STATUSES = [
        ResponseStatus::SUCCESS,
        ResponseStatus::PARTIAL,
        ResponseStatus::_EMPTY,
    ];

    private const DEFAULT_TIMEOUT_SECONDS = 300.0;
    private const DEFAULT_INITIAL_INTERVAL_SECONDS = 2.0;
    private const DEFAULT_MAX_INTERVAL_SECONDS = 15.0;
    private const BACKOFF_MULTIPLIER = 1.5;
    private const MAX_CONSECUTIVE_POLL_FAILURES = 3;

    private Configuration $configuration;

    private ClientInterface $httpClient;

    /** @var array<string, object> Generated Api instances keyed by accessor name. */
    private array $apis = [];

    /** @var callable(float): void Sleeps for the given number of seconds. */
    private $sleeper;

    /** @var callable(): float Returns a float in [0, 1). */
    private $random;

    /**
     * @param string $apiKey  API key from https://console.gemina.co (sent as X-API-Key).
     * @param string $baseUrl API base URL (override for staging / self-hosted).
     * @param array{
     *     httpClient?: ClientInterface,
     *     sleeper?: callable(float): void,
     *     random?: callable(): float,
     *     apis?: array<string, object>,
     * } $options Advanced/testing hooks: a custom Guzzle client, an injectable
     *            sleep function and RNG for the polling loop, and pre-built
     *            generated Api instances keyed by accessor name
     *            ('documents', 'retrieval', ...).
     */
    public function __construct(string $apiKey, string $baseUrl = self::DEFAULT_BASE_URL, array $options = [])
    {
        $this->configuration = new Configuration();
        if ($apiKey !== '') {
            // The generated client looks the API key up by header name.
            $this->configuration->setApiKey('X-API-Key', $apiKey);
        }
        $this->configuration->setHost(rtrim($baseUrl, '/'));
        $this->configuration->setUserAgent('gemina-sdk-php/' . SdkVersion::VERSION);

        $this->httpClient = $options['httpClient'] ?? new Client();

        $this->sleeper = $options['sleeper'] ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        $this->random = $options['random'] ?? static function (): float {
            return mt_rand() / (mt_getrandmax() + 1);
        };

        foreach ($options['apis'] ?? [] as $name => $api) {
            $this->apis[$name] = $api;
        }
    }

    /**
     * Build a client authenticated with a short-lived session token
     * (Authorization: Bearer) instead of an API key. Session tokens are
     * minted server-side via POST /v1/sessions/token.
     *
     * The factory sends whatever bearer token it is given. A retrieval token
     * from sessions() does not reach the webhooks() group, which needs the
     * account-login JWT (the token the console signs in with).
     */
    public static function withSessionToken(string $token, string $baseUrl = self::DEFAULT_BASE_URL, array $options = []): self
    {
        $client = new self('', $baseUrl, $options);
        $client->configuration->setAccessToken($token);

        return $client;
    }

    public function getConfiguration(): Configuration
    {
        return $this->configuration;
    }

    // ------------------------------------------------------------------
    // Generated API group accessors (lazily constructed, shared transport)
    // ------------------------------------------------------------------

    public function documents(): DocumentApi
    {
        return $this->apis['documents'] ??= new DocumentApi($this->httpClient, $this->configuration);
    }

    public function retrieval(): RetrievalApi
    {
        return $this->apis['retrieval'] ??= new RetrievalApi($this->httpClient, $this->configuration);
    }

    public function chat(): ChatApi
    {
        return $this->apis['chat'] ??= new ChatApi($this->httpClient, $this->configuration);
    }

    public function templates(): TemplatesApi
    {
        return $this->apis['templates'] ??= new TemplatesApi($this->httpClient, $this->configuration);
    }

    public function files(): FilesApi
    {
        return $this->apis['files'] ??= new FilesApi($this->httpClient, $this->configuration);
    }

    public function fileTag(): FileTagApi
    {
        return $this->apis['fileTag'] ??= new FileTagApi($this->httpClient, $this->configuration);
    }

    public function sessions(): SessionsApi
    {
        return $this->apis['sessions'] ??= new SessionsApi($this->httpClient, $this->configuration);
    }

    public function subscriptions(): SubscriptionsApi
    {
        return $this->apis['subscriptions'] ??= new SubscriptionsApi($this->httpClient, $this->configuration);
    }

    public function billing(): BillingApi
    {
        return $this->apis['billing'] ??= new BillingApi($this->httpClient, $this->configuration);
    }

    /**
     * Webhook endpoints and their delivery log. These routes need the
     * account-login token: build the client with withSessionToken(). An API
     * key is refused.
     */
    public function webhooks(): WebhooksApi
    {
        return $this->apis['webhooks'] ??= new WebhooksApi($this->httpClient, $this->configuration);
    }

    // ------------------------------------------------------------------
    // Raw responses
    // ------------------------------------------------------------------

    /**
     * Send a request built by a generated ...Request() method, for example
     * $client->documents()->getDocumentProcessingResultByCorrelationIdRequest($id),
     * and return the response exactly as the API sent it, whatever its
     * status. Its body is the text the API sent: a gzip content coding is
     * decoded, as for a generated call, so the JSON can be read and printed
     * as is. The typed models can't give the body back unchanged: an empty
     * object reads back as an empty array, and a number too big for an int as
     * a float.
     *
     * The request goes out on this client's own HTTP client with the send
     * options a generated call adds (debug stream, client certificate and
     * key), with http_errors off, so a 4xx or 5xx is returned rather than
     * thrown, and with redirects off, so a 3xx is returned rather than
     * followed.
     *
     * @throws ApiException      when no response arrives (a connection or
     *                           other transfer error), as from a generated call.
     * @throws \RuntimeException when the configured debug file can't be opened.
     */
    public function sendRaw(RequestInterface $request): ResponseInterface
    {
        return $this->send($request, [
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::ALLOW_REDIRECTS => false,
        ]);
    }

    // ------------------------------------------------------------------
    // Stateful chat convenience
    // ------------------------------------------------------------------

    /**
     * Start a stateful chat conversation that threads the conversation
     * sessionId across turns for you, so follow-up questions keep context. The
     * full one-shot surface stays available on chat().
     *
     * @param array{endUserId?: string} $options End-user id forwarded with each
     *        turn (API key path only; on the session-token path the token's
     *        signed scope wins server-side).
     */
    public function conversation(array $options = []): GeminaChatConversation
    {
        return new GeminaChatConversation($this->chat(), $options['endUserId'] ?? null);
    }

    // ------------------------------------------------------------------
    // processDocument — the headline one-call flow
    // ------------------------------------------------------------------

    /**
     * Submit a document via the async endpoints, poll until terminal, and
     * return the typed result. Blocks the calling thread while polling.
     *
     * Terminal semantics:
     * - "success" | "partial" | "empty": the result is returned (check
     *   getStatus(); partial/empty still carry usable data/meta).
     * - "failed": throws GeminaProcessingException carrying the full result.
     * - Deadline exceeded: throws GeminaTimeoutException carrying the
     *   correlation ID and the last seen result.
     *
     * @param string|\SplFileObject|UrlSource $source File path, open file, or
     *        a UrlSource pointing at a downloadable document.
     * @param string[] $extractionTypes Non-empty list of extraction types
     *        (values of \Gemina\Sdk\Model\UploadExtractionTypeEnum, e.g.
     *        'invoice_headers').
     * @param array{
     *     externalId?: string,
     *     templateId?: string,
     *     modelType?: string,
     *     thinking?: bool,
     *     evaluation?: bool,
     *     correction?: bool,
     *     includeCoordinates?: bool,
     *     endUserId?: string,
     *     timeoutSeconds?: float,
     *     initialIntervalSeconds?: float,
     *     maxIntervalSeconds?: float,
     *     sleeper?: callable(float): void,
     *     random?: callable(): float,
     * } $options Endpoint form fields plus polling knobs. externalId defaults
     *            to a generated unique ID.
     *
     * @throws GeminaException           Malformed server response / bad input.
     * @throws GeminaProcessingException Terminal "failed" status: the API's
     *                                   failed envelope on the submit, whatever
     *                                   its HTTP status (with getHttpStatus(),
     *                                   getResponseBody() and the ApiException as
     *                                   getPrevious(), as submitDocument()
     *                                   raises it), or a failed result while
     *                                   polling (usually served as HTTP 500).
     * @throws GeminaTimeoutException    Polling deadline exceeded.
     * @throws ApiException              Transport/HTTP errors pass through unwrapped.
     *                                   Submit errors are never retried; transient
     *                                   poll errors are retried on the backoff
     *                                   schedule and rethrown unchanged after 3
     *                                   consecutive failures.
     */
    public function processDocument(
        string|\SplFileObject|UrlSource $source,
        array $extractionTypes,
        array $options = [],
    ): DocumentProcessingResultOutDTO {
        if ($extractionTypes === []) {
            throw new GeminaException('extractionTypes must be a non-empty list.');
        }

        try {
            $result = $this->submit($source, $extractionTypes, $options);
        } catch (ApiException $e) {
            $body = $e->getResponseBody();
            throw (is_string($body) ? $this->failedEnvelopeException($e->getCode(), $body, $e) : null) ?? $e;
        }

        if ($this->isTerminal($result)) {
            return $this->finalize($result);
        }

        $meta = $result->getMeta();
        $correlationId = $meta !== null ? $meta->getCorrelationId() : null;
        if ($correlationId === null || $correlationId === '') {
            throw new GeminaException(
                'Server returned a non-terminal response without meta.correlationId.',
            );
        }

        return $this->pollUntilTerminal($correlationId, $result, $options);
    }

    /**
     * Submit a document once and return the accepted result without waiting,
     * so you can save meta.correlationId before you read the result yourself
     * (documents()->getDocumentProcessingResultByCorrelationId()). The request
     * is exactly processDocument()'s: the same endpoints, encoding and form
     * fields. It makes one submission and never polls.
     *
     * Takes processDocument()'s $options; the polling keys (timeoutSeconds,
     * the intervals, sleeper, random) do not apply and are ignored.
     *
     * - "success" | "partial" | "empty": returned as is.
     * - Any other status ("pending", "in_process", or one this SDK doesn't
     *   know): returned when it carries meta.correlationId; without one it
     *   throws GeminaException (malformed server response).
     * - The API's failed envelope (status "failed" with an errors list of
     *   objects), whatever the HTTP status: throws GeminaProcessingException
     *   carrying the result.
     * - Any other status outside 200-299: throws ApiException, as the
     *   generated client builds it.
     * - A 2xx body that is not a JSON object, says "failed" without an errors
     *   list of objects, or can't be read as a result: throws GeminaException
     *   (malformed).
     *
     * The helper's errors carry the response's getHttpStatus() and exact
     * getResponseBody(). The file submit is processDocument()'s hand-built
     * request; the URL submit is built by the generated
     * createWebDocumentProcessingRequestRequest(). Both are sent on this
     * client's Guzzle client with http_errors off, so the body is read before
     * the result model reads it.
     *
     * @param string|\SplFileObject|UrlSource $source File path, open file, or
     *        a UrlSource pointing at a downloadable document.
     * @param string[] $extractionTypes Non-empty list of extraction types.
     * @param array<string, mixed> $options The form fields, as for processDocument().
     *
     * @throws GeminaException           Malformed server response / bad input.
     * @throws GeminaProcessingException The API's failed envelope.
     * @throws ApiException              Any other non-2xx response, or no response.
     */
    public function submitDocument(
        string|\SplFileObject|UrlSource $source,
        array $extractionTypes,
        array $options = [],
    ): DocumentProcessingResultOutDTO {
        if ($extractionTypes === []) {
            throw new GeminaException('extractionTypes must be a non-empty list.');
        }

        $externalId = $this->externalId($options);
        $request = $source instanceof UrlSource
            ? $this->documents()->createWebDocumentProcessingRequestRequest(
                $this->webUpload($source, $extractionTypes, $externalId, $options),
            )
            : $this->fileSubmitRequest($this->toFileObject($source), $extractionTypes, $externalId, $options);

        return $this->acceptSubmission($request, $this->send($request, [RequestOptions::HTTP_ERRORS => false]));
    }

    /**
     * Wait for a request you submitted earlier, by its correlation ID (the
     * meta.correlationId submitDocument() returned, or the one a
     * GeminaTimeoutException carries), and return the typed result. Nothing is
     * submitted: it polls GET /v1/documents/results/{correlationId} exactly as
     * processDocument() does, on a deadline that starts now, waiting before
     * the first poll.
     *
     * - "success" | "partial" | "empty": the result is returned.
     * - "failed": throws GeminaProcessingException carrying the result.
     * - Deadline exceeded: throws GeminaTimeoutException carrying the
     *   correlation ID and the last polled result (null when no poll
     *   succeeded).
     *
     * @param array{
     *     timeoutSeconds?: float,
     *     initialIntervalSeconds?: float,
     *     maxIntervalSeconds?: float,
     *     sleeper?: callable(float): void,
     *     random?: callable(): float,
     * } $options The polling knobs, as for processDocument().
     *
     * @throws GeminaProcessingException Terminal "failed" status.
     * @throws GeminaTimeoutException    Polling deadline exceeded.
     * @throws ApiException              A poll error, after 3 consecutive
     *                                   ones, rethrown unchanged.
     */
    public function waitForProcessingResult(string $correlationId, array $options = []): DocumentProcessingResultOutDTO
    {
        return $this->pollUntilTerminal($correlationId, null, $options);
    }

    /**
     * Wait until one document is searchable: its retrieval scope, the exact
     * $externalId together with $endUserId (or, when $endUserId is null, the
     * end user a session token is pinned to), reports indexingState "ready".
     * Returns that query's meta.
     *
     * Each poll is one structured retrieval query ({mode: "structured",
     * limit: 1, filters: {externalId, endUserId}}), so each counts against
     * the retrieval fair-use rate limit. Polls are spaced as processDocument()
     * spaces them, waiting before the first one. Readiness is reported only
     * for a document submitted with an endUserId (or under a pinned token); a
     * scope that matches no document reads "preparing" until the deadline.
     *
     * - "ready": the meta is returned.
     * - "preparing": polls again.
     * - "unavailable" (a failed extraction, no indexable content, or indexing
     *   skipped), no indexingState (the query had no end user), or a state
     *   this SDK doesn't know: throws GeminaIndexingException at once, with
     *   reason unavailable, no_state or unknown_state.
     * - Deadline exceeded: throws GeminaIndexingException with reason timeout
     *   and the last meta polled.
     *
     * @param array{
     *     timeoutSeconds?: float,
     *     initialIntervalSeconds?: float,
     *     maxIntervalSeconds?: float,
     *     sleeper?: callable(float): void,
     *     random?: callable(): float,
     * } $options The polling knobs, as for processDocument().
     *
     * @throws GeminaException         $externalId is empty (nothing is sent),
     *                                 or the query's response is malformed.
     * @throws GeminaIndexingException The scope will not become ready, or the
     *                                 deadline passed.
     * @throws ApiException            A query error (a 403 without a Document
     *                                 Intelligence plan, a 429), after 3
     *                                 consecutive ones, rethrown unchanged.
     */
    public function waitForIndexingReady(string $externalId, ?string $endUserId = null, array $options = []): QueryMetaDTO
    {
        if ($externalId === '') {
            throw new GeminaException('externalId must be a non-empty string.');
        }

        $filters = ['external_id' => $externalId];
        if ($endUserId !== null) {
            $filters['end_user_id'] = $endUserId;
        }
        $query = new RetrievalQueryInDTO([
            'mode' => 'structured',
            'limit' => 1,
            'filters' => new RetrievalFiltersDTO($filters),
        ]);
        $scope = $endUserId === null
            ? sprintf('externalId "%s" (end user from the session token)', $externalId)
            : sprintf('externalId "%s", endUserId "%s"', $externalId, $endUserId);

        return $this->pollUntil(
            fn (): QueryMetaDTO => $this->queryMeta($this->retrieval()->retrievalQuery($query)),
            function (QueryMetaDTO $meta) use ($externalId, $endUserId, $scope): bool {
                $state = $meta->getIndexingState();
                if ($state === QueryMetaDTO::INDEXING_STATE_READY) {
                    return true;
                }
                if ($state === QueryMetaDTO::INDEXING_STATE_PREPARING) {
                    return false;
                }
                [$reason, $message] = match ($state) {
                    QueryMetaDTO::INDEXING_STATE_UNAVAILABLE => [
                        GeminaIndexingReason::UNAVAILABLE,
                        sprintf('Indexing is unavailable for %s: a failed extraction, no indexable content, or indexing skipped. It will not become ready.', $scope),
                    ],
                    null => [
                        GeminaIndexingReason::NO_STATE,
                        sprintf('The retrieval query reported no indexingState for %s: readiness is reported only for a scope with an end user. Pass endUserId, or use a session token pinned to an end user.', $scope),
                    ],
                    default => [
                        GeminaIndexingReason::UNKNOWN_STATE,
                        sprintf('The retrieval query reported indexingState "%s", which this SDK does not know, for %s.', $state, $scope),
                    ],
                };
                throw new GeminaIndexingException($reason, $message, $externalId, $endUserId, $meta);
            },
            fn (?QueryMetaDTO $last): GeminaIndexingException => new GeminaIndexingException(
                GeminaIndexingReason::TIMEOUT,
                sprintf(
                    'Timed out waiting for %s to be searchable (last indexingState: %s).',
                    $scope,
                    $last?->getIndexingState() ?? 'none',
                ),
                $externalId,
                $endUserId,
                $last,
            ),
            null,
            $options,
        );
    }

    /**
     * Add extraction types to a document Gemina already stores, then poll until
     * terminal and return the typed result — the add-on twin of
     * {@see processDocument} for a document you uploaded earlier (via
     * processDocument, FileTag or an MCP tool), addressed by its id. No file is
     * re-uploaded: the stored document is re-extracted with the new
     * $extractionTypes. Billing and page limits apply per added type exactly as
     * on an upload.
     *
     * Reuses the $options bag; the upload-only externalId/endUserId keys do not
     * apply and are ignored. Terminal semantics match processDocument: failed
     * throws {@see GeminaProcessingException} and the deadline throws
     * {@see GeminaTimeoutException}. The add-on request itself is never retried —
     * a rejected request (404 unknown document, 409 type already present, 410
     * content purged, 422 custom_template without a template, 429 out of
     * credits / over quota) surfaces as {@see ApiException}.
     *
     * @param string[] $extractionTypes
     * @param array<string, mixed> $options
     */
    public function addExtractionsAndWait(
        string $documentId,
        array $extractionTypes,
        array $options = [],
    ): DocumentProcessingResultOutDTO {
        if ($extractionTypes === []) {
            throw new GeminaException('extractionTypes must be a non-empty list.');
        }

        $dto = new AddExtractionsInDTO([
            'extraction_types' => $extractionTypes,
            'template_id' => $options['templateId'] ?? null,
            'model_type' => $options['modelType'] ?? null,
            'thinking' => $options['thinking'] ?? null,
            'evaluation' => $options['evaluation'] ?? null,
            'correction' => $options['correction'] ?? null,
            'include_coordinates' => $options['includeCoordinates'] ?? null,
        ]);

        // The add-on POST dispatches async work; it never returns a terminal
        // failed processing result inline. Every ApiException here is an
        // endpoint rejection (404/409/410/422/429) — propagate it unchanged
        // rather than misreading a generic error envelope (which also carries
        // status=failed) as a processing failure.
        $submitted = $this->documents()->addDocumentExtractions($documentId, $dto);

        // The add-on's pollCorrelationId is the document's owning correlation,
        // so the existing results endpoint and poll loop apply unchanged.
        return $this->pollUntilTerminal($submitted->getPollCorrelationId(), null, $options);
    }

    /**
     * Poll GET /v1/documents/results/{correlationId} with jittered exponential
     * backoff until a terminal status. Shared by {@see processDocument},
     * {@see waitForProcessingResult} and {@see addExtractionsAndWait}.
     * $initialResult seeds the value carried by {@see GeminaTimeoutException}
     * if the deadline passes before the first successful poll (the submit
     * result for uploads; null for a saved correlation ID and for the add-on
     * path, whose submit response is a document view, not a processing result).
     *
     * @param array<string, mixed> $options
     */
    private function pollUntilTerminal(
        string $correlationId,
        ?DocumentProcessingResultOutDTO $initialResult,
        array $options,
    ): DocumentProcessingResultOutDTO {
        return $this->finalize($this->pollUntil(
            function () use ($correlationId): DocumentProcessingResultOutDTO {
                try {
                    return $this->expectResult(
                        $this->documents()->getDocumentProcessingResultByCorrelationId($correlationId),
                    );
                } catch (ApiException $e) {
                    // A terminal failed result served as an HTTP error is not
                    // transient: the processing error leaves the loop at once.
                    throw $this->failedResultException($e) ?? $e;
                }
            },
            fn (DocumentProcessingResultOutDTO $result): bool => $this->isTerminal($result),
            fn (?DocumentProcessingResultOutDTO $last): GeminaTimeoutException => new GeminaTimeoutException($correlationId, $last),
            $initialResult,
            $options,
        ));
    }

    /**
     * The polling schedule both waits share: wait (the interval starts at
     * initialIntervalSeconds, grows x1.5 per attempt, is capped at
     * maxIntervalSeconds and jittered by [0.8, 1.2]), then $poll, until
     * $isDone accepts what it returned. The deadline (timeoutSeconds) counts
     * the waits; once it has passed, $timeoutError's exception is thrown with
     * the last value $poll returned (or $last when none did).
     *
     * An ApiException from $poll is a transient failure (the request is
     * already accepted; a load-balancer blip must not orphan it): polling
     * continues on the same schedule, and after MAX_CONSECUTIVE_POLL_FAILURES
     * in a row the last one is rethrown unchanged. Anything else $poll or
     * $isDone throws leaves the loop at once.
     *
     * @template T of object
     * @param callable(): T $poll
     * @param callable(T): bool $isDone
     * @param callable(?T): GeminaException $timeoutError
     * @param ?T $last
     * @param array<string, mixed> $options
     * @return T
     */
    private function pollUntil(
        callable $poll,
        callable $isDone,
        callable $timeoutError,
        ?object $last,
        array $options,
    ): object {
        $timeoutSeconds = (float) ($options['timeoutSeconds'] ?? self::DEFAULT_TIMEOUT_SECONDS);
        $initialIntervalSeconds = (float) ($options['initialIntervalSeconds'] ?? self::DEFAULT_INITIAL_INTERVAL_SECONDS);
        $maxIntervalSeconds = (float) ($options['maxIntervalSeconds'] ?? self::DEFAULT_MAX_INTERVAL_SECONDS);
        $sleeper = $options['sleeper'] ?? $this->sleeper;
        $random = $options['random'] ?? $this->random;

        $nominalInterval = $initialIntervalSeconds;
        $elapsedSeconds = 0.0;
        $consecutivePollFailures = 0;

        while (true) {
            if ($elapsedSeconds >= $timeoutSeconds) {
                throw $timeoutError($last);
            }

            $jitter = 0.8 + 0.4 * (float) $random();
            $waitSeconds = min($nominalInterval, $maxIntervalSeconds) * $jitter;
            $sleeper($waitSeconds);
            $elapsedSeconds += $waitSeconds;
            $nominalInterval *= self::BACKOFF_MULTIPLIER;

            try {
                $last = $poll();
                $consecutivePollFailures = 0;
            } catch (ApiException $e) {
                if (++$consecutivePollFailures >= self::MAX_CONSECUTIVE_POLL_FAILURES) {
                    throw $e;
                }

                continue;
            }

            if ($isDone($last)) {
                return $last;
            }
        }
    }

    /**
     * The meta of a retrieval query's response; a response that is not the
     * query result, or has no meta, is malformed.
     */
    private function queryMeta(mixed $response): QueryMetaDTO
    {
        if (!$response instanceof RetrievalQueryOutDTO) {
            throw new GeminaException(sprintf(
                'Unexpected response type from the retrieval query: %s',
                get_debug_type($response),
            ));
        }
        // Required by the spec, but the deserializer leaves a missing meta null.
        $meta = $response->getMeta();
        if ($meta === null) {
            throw new GeminaException('Malformed server response: the retrieval query response has no meta.');
        }

        return $meta;
    }

    /**
     * processDocument()'s submit: the URL through the generated typed call,
     * the file through the hand-built multipart request.
     *
     * @param string[] $extractionTypes
     * @param array<string, mixed> $options
     */
    private function submit(
        string|\SplFileObject|UrlSource $source,
        array $extractionTypes,
        array $options,
    ): DocumentProcessingResultOutDTO {
        $externalId = $this->externalId($options);

        if ($source instanceof UrlSource) {
            return $this->expectResult(
                $this->documents()->createWebDocumentProcessingRequest(
                    $this->webUpload($source, $extractionTypes, $externalId, $options),
                ),
            );
        }

        return $this->submitFileMultipart(
            $this->fileSubmitRequest($this->toFileObject($source), $extractionTypes, $externalId, $options),
        );
    }

    /** @param array<string, mixed> $options */
    private function externalId(array $options): string
    {
        return (string) ($options['externalId'] ?? ('php-sdk-' . bin2hex(random_bytes(8))));
    }

    /**
     * The URL submit's body, shared by processDocument() and submitDocument().
     *
     * @param string[] $extractionTypes
     * @param array<string, mixed> $options
     */
    private function webUpload(
        UrlSource $source,
        array $extractionTypes,
        string $externalId,
        array $options,
    ): WebDocumentUploadInDTO {
        return new WebDocumentUploadInDTO([
            'url' => $source->url,
            'external_id' => $externalId,
            'extraction_types' => $extractionTypes,
            'correction' => $options['correction'] ?? null,
            'end_user_id' => $options['endUserId'] ?? null,
            'evaluation' => $options['evaluation'] ?? null,
            'include_coordinates' => $options['includeCoordinates'] ?? null,
            'model_type' => $options['modelType'] ?? null,
            'template_id' => $options['templateId'] ?? null,
            'thinking' => $options['thinking'] ?? null,
        ]);
    }

    /**
     * POST /api/v1/documents/requests (multipart), shared by
     * processDocument() and submitDocument().
     *
     * Hand-built instead of the generated
     * DocumentApi::createDocumentProcessingRequest(): the generated
     * FormDataProcessor flattens list form fields into bracket notation
     * ("extraction_types[0]"), which the API rejects — it expects repeated
     * "extraction_types" parts. Auth, host and user-agent still come from the
     * shared generated Configuration.
     *
     * @param string[] $extractionTypes
     * @param array<string, mixed> $options
     */
    private function fileSubmitRequest(
        \SplFileObject $file,
        array $extractionTypes,
        string $externalId,
        array $options,
    ): RequestInterface {
        $parts = [
            ['name' => 'external_id', 'contents' => $externalId],
        ];
        foreach ($extractionTypes as $extractionType) {
            $parts[] = ['name' => 'extraction_types', 'contents' => (string) $extractionType];
        }

        foreach ([
            'correction' => 'correction',
            'endUserId' => 'end_user_id',
            'evaluation' => 'evaluation',
            'includeCoordinates' => 'include_coordinates',
            'modelType' => 'model_type',
            'templateId' => 'template_id',
            'thinking' => 'thinking',
        ] as $optionKey => $fieldName) {
            if (isset($options[$optionKey])) {
                $parts[] = ['name' => $fieldName, 'contents' => ObjectSerializer::toString($options[$optionKey])];
            }
        }

        $path = $file->getRealPath() !== false ? $file->getRealPath() : $file->getPathname();
        $parts[] = [
            'name' => 'file',
            'contents' => Utils::tryFopen($path, 'rb'),
        ] + UploadPart::fields($file);

        $body = new MultipartStream($parts);
        $headers = [
            'Content-Type' => 'multipart/form-data; boundary=' . $body->getBoundary(),
            'Accept' => 'application/json',
        ];
        if ($this->configuration->getUserAgent()) {
            $headers['User-Agent'] = $this->configuration->getUserAgent();
        }
        $apiKey = $this->configuration->getApiKeyWithPrefix('X-API-Key');
        if ($apiKey !== null) {
            $headers['X-API-Key'] = $apiKey;
        }
        if (!empty($this->configuration->getAccessToken())) {
            $headers['Authorization'] = 'Bearer ' . $this->configuration->getAccessToken();
        }

        return new Request(
            'POST',
            $this->configuration->getHost() . '/api/v1/documents/requests',
            $headers,
            $body,
        );
    }

    /**
     * processDocument()'s file submit: sends the request and raises any status
     * outside 200-299 as the generated ApiException, for consistency with the
     * generated calls.
     */
    private function submitFileMultipart(RequestInterface $request): DocumentProcessingResultOutDTO
    {
        $response = $this->send($request);

        $statusCode = $response->getStatusCode();
        $content = (string) $response->getBody();

        if ($statusCode < 200 || $statusCode > 299) {
            throw $this->httpError($request, $response, $content);
        }

        try {
            $decoded = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new GeminaException(
                'Server returned a non-JSON response from the document submit endpoint.',
                0,
                $e,
            );
        }

        return $this->expectResult(
            ObjectSerializer::deserialize($decoded, DocumentProcessingResultOutDTO::class),
        );
    }

    /**
     * Send on the shared HTTP client with the options a generated call sends
     * with (debug stream, client certificate and key), raising transfer
     * errors as the generated ApiException, the way the generated calls do.
     *
     * @param array<string, mixed> $options Further Guzzle request options.
     *
     * @throws ApiException      when no response arrives, or on an HTTP error
     *                           status unless http_errors is off.
     * @throws \RuntimeException when the configured debug file can't be opened.
     */
    private function send(RequestInterface $request, array $options = []): ResponseInterface
    {
        try {
            return $this->httpClient->send(
                $request,
                $options + HttpClientOptions::fromConfiguration($this->configuration),
            );
        } catch (RequestException $e) {
            throw new ApiException(
                sprintf('[%d] %s', (int) $e->getCode(), $e->getMessage()),
                (int) $e->getCode(),
                $e->getResponse() !== null ? $e->getResponse()->getHeaders() : null,
                $e->getResponse() !== null ? (string) $e->getResponse()->getBody() : null,
            );
        } catch (ConnectException $e) {
            throw new ApiException(
                sprintf('[%d] %s', (int) $e->getCode(), $e->getMessage()),
                (int) $e->getCode(),
                null,
                null,
            );
        }
    }

    private function toFileObject(string|\SplFileObject $source): \SplFileObject
    {
        if ($source instanceof \SplFileObject) {
            return $source;
        }

        if (!is_file($source)) {
            throw new GeminaException(sprintf('File not found: %s', $source));
        }

        return new \SplFileObject($source, 'rb');
    }

    private function expectResult(mixed $response): DocumentProcessingResultOutDTO
    {
        if (!$response instanceof DocumentProcessingResultOutDTO) {
            throw new GeminaException(sprintf(
                'Unexpected response type from the document endpoint: %s',
                get_debug_type($response),
            ));
        }

        return $response;
    }

    /**
     * The API reports a terminally failed document as an HTTP 500 whose body
     * IS a DocumentProcessingResultOutDTO with status=failed, which the
     * generated client (and the hand-built submit) surface as ApiException.
     * If the exception's response body parses to such a failed result, return
     * the GeminaProcessingException to throw instead; otherwise return null —
     * the caller then treats the original ApiException as transport-level
     * (submit: rethrown unchanged; poll: retried as a transient failure).
     */
    private function failedResultException(ApiException $e): ?GeminaProcessingException
    {
        $body = $e->getResponseBody();
        if (!is_string($body) || $body === '') {
            return null;
        }

        try {
            $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_object($decoded)) {
            return null;
        }

        try {
            $result = ObjectSerializer::deserialize($decoded, DocumentProcessingResultOutDTO::class);
        } catch (\Throwable) {
            return null;
        }

        if ($result instanceof DocumentProcessingResultOutDTO
            && (string) $result->getStatus() === ResponseStatus::FAILED
        ) {
            return new GeminaProcessingException($result);
        }

        return null;
    }

    /**
     * submitDocument()'s rule for its response, read from the body as
     * received, before the result model reads it (contract §2): the API's
     * failed envelope throws GeminaProcessingException; any other status
     * outside 200-299 throws ApiException, as the generated client builds it;
     * a 2xx body that is not a JSON object, says "failed", or can't be read as
     * a result throws the malformed-response GeminaException. Then the submit
     * rule: the three successful terminal statuses return, and every other
     * status needs meta.correlationId.
     */
    private function acceptSubmission(
        RequestInterface $request,
        ResponseInterface $response,
    ): DocumentProcessingResultOutDTO {
        $status = $response->getStatusCode();
        $content = (string) $response->getBody();

        $failure = $this->failedEnvelopeException($status, $content);
        if ($failure !== null) {
            throw $failure;
        }

        if ($status < 200 || $status > 299) {
            throw $this->httpError($request, $response, $content);
        }

        $body = $this->decodeObject($content);
        if ($body === null) {
            throw $this->malformed('the submit response body is not a JSON object', $status, $content);
        }
        if ($this->saysFailed($body)) {
            throw $this->malformed('a failed submit response without an errors list of objects', $status, $content);
        }

        try {
            $result = $this->expectResult(ObjectSerializer::deserialize($body, DocumentProcessingResultOutDTO::class));
        } catch (\InvalidArgumentException $modelRejected) {
            throw $this->malformed('the result model can\'t read the submit response', $status, $content, $modelRejected);
        }

        if (in_array((string) $result->getStatus(), self::SUCCESSFUL_TERMINAL_STATUSES, true)) {
            return $result;
        }
        $correlationId = $result->getMeta() !== null ? $result->getMeta()->getCorrelationId() : null;
        if ($correlationId === null || $correlationId === '') {
            throw $this->malformed(
                sprintf('a submit response with status "%s" has no meta.correlationId', (string) $result->getStatus()),
                $status,
                $content,
            );
        }

        return $result;
    }

    /**
     * The error for the API's failed envelope (api_exception_handlers.py): a
     * JSON object with status "failed" and an errors list of JSON objects,
     * sent with any HTTP status and with meta null or not. Its result is read
     * from a copy in which a missing data is null and a missing or null meta
     * is {}; the error keeps the body as received, and $previous (the
     * ApiException processDocument()'s submit raised for it). A copy the
     * result model still rejects gives the malformed-response GeminaException
     * instead. Null for any other body.
     */
    private function failedEnvelopeException(int $status, string $content, ?\Throwable $previous = null): ?GeminaException
    {
        $envelope = $this->decodeObject($content);
        if ($envelope === null || !$this->saysFailed($envelope) || !$this->isListOfObjects($envelope->errors ?? null)) {
            return null;
        }

        $readable = clone $envelope;
        if (!property_exists($readable, 'data')) {
            $readable->data = null;
        }
        if (!isset($readable->meta)) {
            $readable->meta = new \stdClass();
        }

        try {
            $result = $this->expectResult(ObjectSerializer::deserialize($readable, DocumentProcessingResultOutDTO::class));
        } catch (\InvalidArgumentException $modelRejected) {
            return $this->malformed('the result model can\'t read the failed submit response', $status, $content, $modelRejected);
        }

        return new GeminaProcessingException($result, null, $status, $content, $previous);
    }

    /**
     * The ApiException for a response outside 200-299 that the HTTP client
     * returned, as a generated document submit builds it
     * (DocumentApi::createDocumentProcessingRequestWithHttpInfo and its web
     * twin): the status, headers and body, and for a 422 the FastAPI
     * validation error as its response object.
     */
    private function httpError(RequestInterface $request, ResponseInterface $response, string $content): ApiException
    {
        $status = $response->getStatusCode();
        $error = new ApiException(
            sprintf('[%d] Error connecting to the API (%s)', $status, (string) $request->getUri()),
            $status,
            $response->getHeaders(),
            $content,
        );
        if ($status === 422) {
            $error->setResponseObject(
                ObjectSerializer::deserialize($content, HTTPValidationError::class, $response->getHeaders()),
            );
        }

        return $error;
    }

    /** The body as a JSON object, or null when it is not JSON or not an object. */
    private function decodeObject(string $content): ?\stdClass
    {
        try {
            $decoded = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return $decoded instanceof \stdClass ? $decoded : null;
    }

    private function saysFailed(\stdClass $body): bool
    {
        return ($body->status ?? null) === ResponseStatus::FAILED;
    }

    private function isListOfObjects(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!$item instanceof \stdClass) {
                return false;
            }
        }

        return true;
    }

    private function malformed(
        string $reason,
        int $status,
        string $content,
        ?\Throwable $previous = null,
    ): GeminaException {
        return new GeminaException('Malformed server response: ' . $reason, 0, $previous, $status, $content);
    }

    private function isTerminal(DocumentProcessingResultOutDTO $result): bool
    {
        return !in_array((string) $result->getStatus(), self::NON_TERMINAL_STATUSES, true);
    }

    private function finalize(DocumentProcessingResultOutDTO $result): DocumentProcessingResultOutDTO
    {
        if ((string) $result->getStatus() === ResponseStatus::FAILED) {
            throw new GeminaProcessingException($result);
        }

        return $result;
    }
}
