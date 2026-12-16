<?php

declare(strict_types=1);

namespace Gemina\Sdk\Tests;

use Gemina\Sdk\Api\DocumentApi;
use Gemina\Sdk\Api\EnterpriseApi;
use Gemina\Sdk\Api\WebhooksApi;
use Gemina\Sdk\ApiException;
use Gemina\Sdk\GeminaClient;
use Gemina\Sdk\GeminaException;
use Gemina\Sdk\GeminaProcessingException;
use Gemina\Sdk\GeminaTimeoutException;
use Gemina\Sdk\Model\DocumentProcessingMetaOutDTO;
use Gemina\Sdk\Model\DocumentProcessingResultOutDTO;
use Gemina\Sdk\Model\EnterpriseTransactionListOutDTO;
use Gemina\Sdk\Model\ExtractionsViewOutDTO;
use Gemina\Sdk\Model\HTTPValidationError;
use Gemina\Sdk\Model\UsageSummaryOutDTO;
use Gemina\Sdk\Model\WebDocumentUploadInDTO;
use Gemina\Sdk\Model\WebhookEndpointCreateInDTO;
use Gemina\Sdk\SdkVersion;
use Gemina\Sdk\UrlSource;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class GeminaClientTest extends TestCase
{
    use MultipartParts;

    private const CORRELATION_ID = 'corr-123';

    private const SAMPLE_URL = 'https://api.gemina.co/api/v1/users/tutorial-samples/invoice/2/sample-invoice-1.png';

    /** @var list<float> */
    private array $sleeps = [];

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $httpHistory = [];

    private string $tempFile = '';

    protected function tearDown(): void
    {
        if ($this->tempFile !== '' && is_file($this->tempFile)) {
            unlink($this->tempFile);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Construction / auth wiring
    // ------------------------------------------------------------------

    public function testConstructorWiresApiKeyHostAndUserAgent(): void
    {
        $client = new GeminaClient('test-key', 'https://api.example.test/');
        $config = $client->getConfiguration();

        self::assertSame('test-key', $config->getApiKey('X-API-Key'));
        self::assertSame('https://api.example.test', $config->getHost());
        self::assertSame('gemina-sdk-php/' . SdkVersion::VERSION, $config->getUserAgent());
        self::assertSame('', $config->getAccessToken());
    }

    public function testWithSessionTokenUsesBearerInsteadOfApiKey(): void
    {
        $client = GeminaClient::withSessionToken('session-token', 'https://api.example.test');
        $config = $client->getConfiguration();

        self::assertSame('session-token', $config->getAccessToken());
        self::assertNull($config->getApiKey('X-API-Key'));
    }

    public function testWebhooksGroupIsTheGeneratedApiAndIsCached(): void
    {
        $client = GeminaClient::withSessionToken('account-login-jwt', 'https://api.example.test');

        self::assertInstanceOf(WebhooksApi::class, $client->webhooks());
        self::assertSame($client->webhooks(), $client->webhooks());
        self::assertSame($client->getConfiguration(), $client->webhooks()->getConfig());
    }

    public function testAnEndpointCreateWithAFilterSendsTheThreeFieldsByTheirNames(): void
    {
        $keyId = '0d3c1e52-58f1-4c0c-a7de-0d0a3a1b2c3d';
        $created = json_encode([
            'id' => '5f2b7c1e-2b6b-4f0e-9a1c-3d4e5f6a7b8c', 'url' => 'https://example.com/gemina/webhook',
            'enabled' => true, 'notBefore' => '2026-12-04T10:00:00Z', 'secret' => 'whsec_test',
            'scope' => 'selected', 'apiKeyIds' => [$keyId], 'includeConnectedApps' => true, 'disabledReason' => null,
        ]);
        $history = [];
        $handlerStack = HandlerStack::create(new MockHandler([
            new Response(201, ['Content-Type' => 'application/json'], $created),
        ]));
        $handlerStack->push(Middleware::history($history));
        $client = GeminaClient::withSessionToken('account-login-jwt', 'https://api.example.invalid', [
            'httpClient' => new Client(['handler' => $handlerStack]),
        ]);

        $endpoint = $client->webhooks()->createWebhookEndpoint(new WebhookEndpointCreateInDTO([
            'url' => 'https://example.com/gemina/webhook',
            'scope' => WebhookEndpointCreateInDTO::SCOPE_SELECTED,
            'api_key_ids' => [$keyId],
            'include_connected_apps' => true,
        ]));

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/api/v1/webhooks/endpoints', $request->getUri()->getPath());
        self::assertSame([
            'apiKeyIds' => [$keyId],
            'includeConnectedApps' => true,
            'scope' => 'selected',
            'url' => 'https://example.com/gemina/webhook',
        ], json_decode((string) $request->getBody(), true));

        self::assertSame('selected', $endpoint->getScope());
        self::assertSame([$keyId], $endpoint->getApiKeyIds());
        self::assertTrue($endpoint->getIncludeConnectedApps());
        self::assertSame('whsec_test', $endpoint->getSecret());
    }

    /**
     * The body staging answered GET /api/v1/enterprise/me/usage with on
     * 2026-12-15, as sent but for the contract id: the times carry microseconds and no offset.
     */
    private const USAGE_SUMMARY_BODY = '{"createdAt":null,"createdAtTimestamp":null,"contractId":"0f6d2a41-3b7e-4c58-9a10-5d2e8c7b4f13",'
        . '"periodStart":"2026-12-01T00:00:00","periodEnd":"2027-01-01T00:00:00","totalUsageCents":10,'
        . '"lineItems":[{"createdAt":null,"createdAtTimestamp":null,"operationType":"header","modelType":"velox",'
        . '"featureType":"basic","units":6,"totalCostCents":9,"totalBeforeDiscountCents":9,"totalDiscountCents":0},'
        . '{"createdAt":null,"createdAtTimestamp":null,"operationType":"index","modelType":"invictus",'
        . '"featureType":"basic","units":1,"totalCostCents":1,"totalBeforeDiscountCents":1,"totalDiscountCents":0}],'
        . '"dataRefreshedAt":"2026-12-15T21:19:52.214325"}';

    /**
     * A Guzzle client that records each request and answers 200 with the
     * next JSON body.
     *
     * @param list<string> $bodies
     * @param array<int, array<string, mixed>> $history
     */
    private static function guzzleAnswering(array $bodies, array &$history): Client
    {
        $handlerStack = HandlerStack::create(new MockHandler(array_map(
            static fn (string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body),
            $bodies,
        )));
        $handlerStack->push(Middleware::history($history));

        return new Client(['handler' => $handlerStack]);
    }

    public function testTheUsageSummaryReadsTheRefreshTimeAndNullOrAMissingKeyAsNull(): void
    {
        $withNull = json_decode(self::USAGE_SUMMARY_BODY, true);
        $withNull['dataRefreshedAt'] = null;
        $withoutKey = json_decode(self::USAGE_SUMMARY_BODY, true);
        unset($withoutKey['dataRefreshedAt']); // an API older than 1.18.0
        $history = [];
        $guzzle = self::guzzleAnswering(
            [self::USAGE_SUMMARY_BODY, (string) json_encode($withNull), (string) json_encode($withoutKey)],
            $history,
        );
        $client = GeminaClient::withSessionToken('account-login-jwt', 'https://api.example.invalid', ['httpClient' => $guzzle]);
        // The facade has no enterprise accessor: the generated group, built on
        // the client's transport and configuration as the facade builds its own.
        $enterprise = new EnterpriseApi($guzzle, $client->getConfiguration());

        // A zone that is not UTC, so the test shows which one the offset-less
        // wire value is read in.
        $zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Jerusalem');
        try {
            $usage = $enterprise->getMyUsage();
        } finally {
            date_default_timezone_set($zone);
        }

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/enterprise/me/usage', $request->getUri()->getPath());
        self::assertSame('Bearer account-login-jwt', $request->getHeaderLine('Authorization'));
        self::assertInstanceOf(UsageSummaryOutDTO::class, $usage);
        $refreshedAt = $usage->getDataRefreshedAt();
        self::assertInstanceOf(\DateTime::class, $refreshedAt);
        // Every microsecond is kept. The wire value has no offset, and
        // `new \DateTime()` reads it in PHP's default time zone: as LOCAL
        // time, not as the UTC time the API means. Here that is 21:19 in
        // Jerusalem (UTC+2), two hours before the instant the API sent.
        self::assertSame('2026-12-15T21:19:52.214325', $refreshedAt->format('Y-m-d\TH:i:s.u'));
        self::assertSame('Asia/Jerusalem', $refreshedAt->getTimezone()->getName());
        self::assertSame(7200, $refreshedAt->getOffset());
        self::assertSame(
            (new \DateTimeImmutable('2026-12-15T21:19:52Z'))->getTimestamp() - 7200,
            $refreshedAt->getTimestamp(),
        );
        self::assertSame(10, $usage->getTotalUsageCents());
        self::assertSame(
            [['header', 6], ['index', 1]],
            array_map(static fn ($item): array => [$item->getOperationType(), $item->getUnits()], $usage->getLineItems() ?? []),
        );

        $usageWithNull = $enterprise->getMyUsage();
        $usageWithoutKey = $enterprise->getMyUsage();

        self::assertCount(3, $history);
        self::assertInstanceOf(UsageSummaryOutDTO::class, $usageWithNull);
        self::assertInstanceOf(UsageSummaryOutDTO::class, $usageWithoutKey);
        self::assertNull($usageWithNull->getDataRefreshedAt());
        self::assertNull($usageWithoutKey->getDataRefreshedAt());
        self::assertSame([10, 10], [$usageWithNull->getTotalUsageCents(), $usageWithoutKey->getTotalUsageCents()]);
        self::assertCount(2, $usageWithNull->getLineItems() ?? []);
        self::assertCount(2, $usageWithoutKey->getLineItems() ?? []);
    }

    public function testAnEnterpriseTransactionReadsTheExactAmountAsAString(): void
    {
        $listed = json_encode([
            'createdAt' => null, 'createdAtTimestamp' => null,
            'servedAt' => '2026-12-15T21:24:10.401122', 'servedAtTimestamp' => 1797369850.401122,
            'count' => 2,
            'transactions' => [
                [
                    'id' => '9b1f4c1e-6a0d-4d53-8a55-2f7a1c0e4b11', 'amountCents' => 2, 'amountCentsDecimal' => '1.35',
                    'createdAt' => '2026-12-15T21:10:03.512345', 'createdAtTimestamp' => 1797369003.512345,
                    'description' => 'header / velox / basic', 'discountCents' => 0, 'discountPercent' => null,
                    'referenceId' => '3c8e2f7a-51d4-4b0a-9e6f-7d2b8a4c1e90',
                    'referenceExternalId' => 'po-1042', 'referenceFilename' => 'invoice-1042.pdf',
                ],
                [
                    'id' => 'c4d7a2b8-0f3e-4a61-b9d2-5e8f1a7c3d06', 'amountCents' => 5, 'amountCentsDecimal' => null,
                    'createdAt' => '2026-12-14T09:02:41.118203', 'createdAtTimestamp' => 1797238961.118203,
                    'description' => 'line_item / invictus / thinking', 'discountCents' => null, 'discountPercent' => null,
                    'referenceId' => null, 'referenceExternalId' => null, 'referenceFilename' => null,
                ],
            ],
        ]);
        $history = [];
        $guzzle = self::guzzleAnswering([(string) $listed], $history);
        $client = GeminaClient::withSessionToken('account-login-jwt', 'https://api.example.invalid', ['httpClient' => $guzzle]);

        $page = (new EnterpriseApi($guzzle, $client->getConfiguration()))->getMyTransactions();

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/enterprise/me/transactions', $request->getUri()->getPath());
        self::assertInstanceOf(EnterpriseTransactionListOutDTO::class, $page);
        self::assertSame(2, $page->getCount());
        [$exact, $older] = $page->getTransactions();
        // The exact charge stays the string the API sent, never a float.
        self::assertSame('1.35', $exact->getAmountCentsDecimal());
        self::assertSame(2, $exact->getAmountCents());
        self::assertNull($older->getAmountCentsDecimal());
        self::assertSame(5, $older->getAmountCents());
    }

    /** A minimal empty page of GET /api/v1/documents/extractions/user. */
    private const EMPTY_EXTRACTIONS_BODY = '{"status":"success",'
        . '"meta":{"count":0,"skip":0,"limit":100,"sortMethod":"desc","filters":{}},"data":{"extractions":[]}}';

    public function testTheExtractionsListPutsTheTimeZoneOnTheWireUnderItsOwnName(): void
    {
        $history = [];
        $client = GeminaClient::withSessionToken('account-login-jwt', 'https://api.example.invalid', [
            'httpClient' => self::guzzleAnswering([self::EMPTY_EXTRACTIONS_BODY], $history),
        ]);

        // The days go as 'YYYY-MM-DD' strings: the generated client cannot
        // send a \DateTime here, though its PHPDoc names one.
        $listed = $client->documents()->findDocumentExtractionsByUser(
            from_date: '2026-12-01',
            to_date: '2026-12-15',
            timezone: 'Asia/Jerusalem',
            sort_field: 'created_at',
        );

        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/documents/extractions/user', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        // timezone sits between to_date and sort_field in the signature: each
        // value must land under its own name.
        self::assertSame('Asia/Jerusalem', $query['timezone'] ?? null);
        self::assertSame('2026-12-01', $query['from_date'] ?? null);
        self::assertSame('2026-12-15', $query['to_date'] ?? null);
        self::assertSame('created_at', $query['sort_field'] ?? null);
        self::assertInstanceOf(ExtractionsViewOutDTO::class, $listed);
        self::assertSame([], $listed->getData()?->getExtractions());
        self::assertSame(0, $listed->getMeta()->getCount());
    }

    /**
     * Every generated API group loads: PHP refuses a whole class when two
     * generated methods share a name (TemplatesApi did, before the
     * operationIdNameMappings in config/php.json).
     */
    public function testEveryGeneratedApiClassLoads(): void
    {
        $files = glob(__DIR__ . '/../lib/Api/*Api.php');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $class = 'Gemina\\Sdk\\Api\\' . basename($file, '.php');
            self::assertInstanceOf($class, new $class());
        }
    }

    // ------------------------------------------------------------------
    // Contract §3.1 — happy path (file submit → 2 non-terminal polls → success)
    // ------------------------------------------------------------------

    public function testHappyPathPollsUntilSuccess(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::exactly(3))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->with(self::CORRELATION_ID)
            ->willReturnOnConsecutiveCalls(
                $this->processingResult('pending'),
                $this->processingResult('in_process'),
                $this->processingResult('success'),
            );

        $client = $this->client($documents, submitResponses: [
            new Response(202, ['Content-Type' => 'application/json'], $this->resultJson('pending')),
        ]);

        $result = $client->processDocument(
            $this->tempInvoicePath(),
            ['invoice_headers', 'invoice_line_items'],
        );

        self::assertSame('success', (string) $result->getStatus());
        self::assertCount(3, $this->sleeps);

        // Exactly one HTTP submit; polling went through the generated API.
        self::assertCount(1, $this->httpHistory);
        $request = $this->httpHistory[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame(
            'https://api.example.invalid/api/v1/documents/requests',
            (string) $request->getUri(),
        );
        self::assertSame('test-api-key', $request->getHeaderLine('X-API-Key'));
        self::assertSame('gemina-sdk-php/' . SdkVersion::VERSION, $request->getHeaderLine('User-Agent'));

        // The multipart body itself is pinned by
        // testGuardFileSubmitSendsEachValueAsItsOwnPlainPart.
        self::assertSame(
            ['invoice_headers', 'invoice_line_items'],
            $this->partValues($this->multipartParts($request), 'extraction_types'),
        );
    }

    // ------------------------------------------------------------------
    // Wire shape of the hand-rolled multipart submit
    // ------------------------------------------------------------------

    /**
     * Guard (passes before and after the 0.17.2 multipart fix): the helper
     * builds this body itself, so it already sends what FastAPI's
     * List[...] = Form(...) needs. Pins it so a change can't regress to the
     * joined list (TypeScript, Python), the JSON-quoted scalars (Java) or the
     * generated FormDataProcessor's "extraction_types[0]" bracket names.
     */
    public function testGuardFileSubmitSendsEachValueAsItsOwnPlainPart(): void
    {
        $client = $this->client($this->mockDocuments(), submitResponses: [
            new Response(200, ['Content-Type' => 'application/json'], $this->resultJson('success')),
        ]);

        $client->processDocument(
            $this->tempInvoicePath(),
            // Not alphabetical, so a sorted or reversed list can't pass.
            ['invoice_line_items', 'invoice_headers'],
            [
                'externalId' => 'wire-two-types',
                'modelType' => 'velox',
                'templateId' => '6f1c2a9e-3b4d-4e5f-8a7b-9c0d1e2f3a4b',
                'thinking' => true,
                'correction' => false,
            ],
        );

        self::assertCount(1, $this->httpHistory);
        $parts = $this->multipartParts($this->httpHistory[0]['request']);

        // Two bare extraction_types parts, one value each, in request order.
        self::assertSame(['invoice_line_items', 'invoice_headers'], $this->partValues($parts, 'extraction_types'));

        // Scalars as plain text, booleans lowercase, the explicit false included.
        self::assertSame(['velox'], $this->partValues($parts, 'model_type'));
        self::assertSame(['6f1c2a9e-3b4d-4e5f-8a7b-9c0d1e2f3a4b'], $this->partValues($parts, 'template_id'));
        self::assertSame(['true'], $this->partValues($parts, 'thinking'));
        self::assertSame(['false'], $this->partValues($parts, 'correction'));
        self::assertSame(['wire-two-types'], $this->partValues($parts, 'external_id'));
        foreach ($parts as $part) {
            if ($part['name'] !== 'file') {
                self::assertNull($part['filename'], $part['name'] . ' was sent as a file');
                self::assertNull($part['contentType'], $part['name'] . ' was sent as ' . $part['contentType']);
            }
        }

        // Options left out (evaluation, include_coordinates, end_user_id) are
        // not sent at all, and nothing goes out in bracket notation.
        $names = array_values(array_unique(array_column($parts, 'name')));
        sort($names);
        self::assertSame(
            ['correction', 'external_id', 'extraction_types', 'file', 'model_type', 'template_id', 'thinking'],
            $names,
        );

        // The file part is unchanged by the extra fields.
        $files = array_values(array_filter($parts, static fn (array $part): bool => $part['name'] === 'file'));
        self::assertCount(1, $files);
        self::assertSame(basename($this->tempInvoicePath()), $files[0]['filename']);
        self::assertSame('image/png', $files[0]['contentType']);
        self::assertSame('fake-image-bytes', $files[0]['value']);
    }

    public function testTerminalFileSubmitResponseSkipsPolling(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::never())
            ->method('getDocumentProcessingResultByCorrelationId');

        $client = $this->client($documents, submitResponses: [
            new Response(200, ['Content-Type' => 'application/json'], $this->resultJson('success')),
        ]);

        $result = $client->processDocument($this->tempInvoicePath(), ['invoice_headers']);

        self::assertSame('success', (string) $result->getStatus());
        self::assertSame(self::CORRELATION_ID, $result->getMeta()->getCorrelationId());
        self::assertSame([], $this->sleeps);
    }

    // ------------------------------------------------------------------
    // Contract §3.2 — terminal "failed"
    // ------------------------------------------------------------------

    public function testFailedStatusThrowsProcessingExceptionCarryingResult(): void
    {
        $failed = $this->processingResult('failed');

        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));
        $documents->method('getDocumentProcessingResultByCorrelationId')
            ->willReturn($failed);

        $client = $this->client($documents);

        try {
            $client->processDocument($this->urlSource(), ['invoice_headers']);
            self::fail('Expected GeminaProcessingException');
        } catch (GeminaProcessingException $e) {
            self::assertSame($failed, $e->getResult());
        }
    }

    // ------------------------------------------------------------------
    // Terminal "failed" reported as HTTP 500 (body IS the failed result)
    // ------------------------------------------------------------------

    public function testPollHttp500WithFailedResultBodyThrowsProcessingException(): void
    {
        $failedBody = json_encode([
            'status' => 'failed',
            'errors' => [['error' => 'Document could not be processed']],
            'meta' => ['correlationId' => self::CORRELATION_ID],
        ], JSON_THROW_ON_ERROR);

        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));
        $documents->expects(self::once())
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willThrowException(new ApiException('[500] Server error', 500, [], $failedBody));

        $client = $this->client($documents);

        try {
            $client->processDocument($this->urlSource(), ['invoice_headers']);
            self::fail('Expected GeminaProcessingException');
        } catch (GeminaProcessingException $e) {
            self::assertSame('failed', (string) $e->getResult()->getStatus());
            self::assertNotEmpty($e->getResult()->getErrors());
            self::assertSame(
                self::CORRELATION_ID,
                $e->getResult()->getMeta()->getCorrelationId(),
            );
        }

        // Failed-result body is terminal — no transient retry happened.
        self::assertCount(1, $this->sleeps);
    }

    // ------------------------------------------------------------------
    // Transient poll failures are retried (contract §2 step 3)
    // ------------------------------------------------------------------

    public function testTransientPollErrorsAreRetriedThenSucceed(): void
    {
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));

        $polls = 0;
        $documents->expects(self::exactly(3))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnCallback(function () use (&$polls): DocumentProcessingResultOutDTO {
                $polls++;
                if ($polls <= 2) {
                    throw new ApiException('[503] Service Unavailable', 503, [], 'upstream connect error');
                }

                return $this->processingResult('success');
            });

        $client = $this->client($documents);
        $result = $client->processDocument($this->urlSource(), ['invoice_headers']);

        self::assertSame('success', (string) $result->getStatus());
        // Backoff schedule continued across the transient failures.
        self::assertEqualsWithDelta([2.0, 3.0, 4.5], $this->sleeps, 1e-9);
    }

    public function testThreeConsecutiveTransientPollErrorsRethrowTheLastOneUnchanged(): void
    {
        $errors = [
            new ApiException('[503] blip 1', 503, [], 'upstream connect error'),
            new ApiException('[502] blip 2', 502, [], ''),
            new ApiException('[503] blip 3', 503, [], json_encode(['detail' => 'boom'], JSON_THROW_ON_ERROR)),
        ];

        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));

        $polls = 0;
        $documents->expects(self::exactly(3))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnCallback(static function () use (&$polls, $errors): DocumentProcessingResultOutDTO {
                throw $errors[$polls++];
            });

        $client = $this->client($documents);

        try {
            $client->processDocument($this->urlSource(), ['invoice_headers']);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame($errors[2], $e);
        }

        self::assertCount(3, $this->sleeps);
    }

    public function testSuccessfulPollResetsTheTransientFailureCounter(): void
    {
        // fail, fail, pending (resets the counter), fail, fail, success —
        // four transient failures total but never three consecutive.
        $script = ['error', 'error', 'pending', 'error', 'error', 'success'];

        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));

        $polls = 0;
        $documents->expects(self::exactly(6))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnCallback(function () use (&$polls, $script): DocumentProcessingResultOutDTO {
                $step = $script[$polls++];
                if ($step === 'error') {
                    throw new ApiException('[503] Service Unavailable', 503, [], 'upstream connect error');
                }

                return $this->processingResult($step);
            });

        $client = $this->client($documents);
        $result = $client->processDocument($this->urlSource(), ['invoice_headers']);

        self::assertSame('success', (string) $result->getStatus());
        self::assertCount(6, $this->sleeps);
    }

    public function testFileSubmitHttp500WithFailedResultBodyThrowsProcessingException(): void
    {
        $failedBody = json_encode([
            'status' => 'failed',
            'errors' => [['error' => 'Unsupported document']],
            'meta' => ['correlationId' => self::CORRELATION_ID],
        ], JSON_THROW_ON_ERROR);

        $documents = $this->mockDocuments();
        $documents->expects(self::never())
            ->method('getDocumentProcessingResultByCorrelationId');

        $client = $this->client($documents, submitResponses: [
            new Response(500, ['Content-Type' => 'application/json'], $failedBody),
        ]);

        try {
            $client->processDocument($this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected GeminaProcessingException');
        } catch (GeminaProcessingException $e) {
            self::assertSame('failed', (string) $e->getResult()->getStatus());
            self::assertNotEmpty($e->getResult()->getErrors());
        }
    }

    // ------------------------------------------------------------------
    // Contract §3.3 — timeout
    // ------------------------------------------------------------------

    public function testTimeoutThrowsTimeoutExceptionWithCorrelationIdAndLastResult(): void
    {
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));
        $documents->method('getDocumentProcessingResultByCorrelationId')
            ->willReturn($this->processingResult('in_process'));

        $client = $this->client($documents);

        try {
            $client->processDocument(
                $this->urlSource(),
                ['invoice_headers'],
                ['timeoutSeconds' => 10.0],
            );
            self::fail('Expected GeminaTimeoutException');
        } catch (GeminaTimeoutException $e) {
            self::assertSame(self::CORRELATION_ID, $e->getCorrelationId());
            self::assertNotNull($e->getLastResult());
            self::assertSame('in_process', (string) $e->getLastResult()->getStatus());
        }

        // jitter = 1.0 → 2.0 + 3.0 + 4.5 = 9.5 after the 3rd poll: the 4th
        // wait is cut to the 0.5 left, and no poll goes out after the deadline.
        self::assertEqualsWithDelta([2.0, 3.0, 4.5, 0.5], $this->sleeps, 0.05);
    }

    // ------------------------------------------------------------------
    // Contract §3.4 — backoff schedule
    // ------------------------------------------------------------------

    public function testBackoffGrowsByOneAndAHalfCappedAtMaxInterval(): void
    {
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));
        $documents->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnOnConsecutiveCalls(
                $this->processingResult('pending'),
                $this->processingResult('pending'),
                $this->processingResult('pending'),
                $this->processingResult('pending'),
                $this->processingResult('pending'),
                $this->processingResult('pending'),
                $this->processingResult('success'),
            );

        $client = $this->client($documents); // random = 0.5 → jitter exactly 1.0
        $client->processDocument(
            $this->urlSource(),
            ['invoice_headers'],
            ['timeoutSeconds' => 1000.0],
        );

        // 2.0 ×1.5 per attempt, nominal capped at 15.0
        self::assertEqualsWithDelta(
            [2.0, 3.0, 4.5, 6.75, 10.125, 15.0, 15.0],
            $this->sleeps,
            1e-9,
        );
    }

    public function testJitterBoundsAreAppliedToTheNominalWait(): void
    {
        // random() = 0.0 → jitter factor is exactly 0.8 (lower bound)
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));
        $documents->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnOnConsecutiveCalls(
                $this->processingResult('pending'),
                $this->processingResult('pending'),
                $this->processingResult('success'),
            );

        $client = $this->client($documents, randomValue: 0.0);
        $client->processDocument($this->urlSource(), ['invoice_headers']);
        self::assertEqualsWithDelta([1.6, 2.4, 3.6], $this->sleeps, 1e-9);

        // random() = 1.0 → jitter factor is exactly 1.2 (upper bound)
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending'));
        $documents->method('getDocumentProcessingResultByCorrelationId')
            ->willReturn($this->processingResult('success'));

        $client = $this->client($documents, randomValue: 1.0);
        $client->processDocument($this->urlSource(), ['invoice_headers']);
        self::assertEqualsWithDelta([2.4], $this->sleeps, 1e-9);

        // Every wait stays within [0.8, 1.2] × nominal
        foreach ([[1.6, 2.0], [2.4, 2.0]] as [$actual, $nominal]) {
            self::assertGreaterThanOrEqual(0.8 * $nominal, $actual);
            self::assertLessThanOrEqual(1.2 * $nominal, $actual);
        }
    }

    // ------------------------------------------------------------------
    // Contract §3.5 — URL source routes to the web endpoint
    // ------------------------------------------------------------------

    public function testUrlSourceRoutesToWebEndpoint(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::once())
            ->method('createWebDocumentProcessingRequest')
            ->with(self::callback(static function (WebDocumentUploadInDTO $dto): bool {
                return $dto->getUrl() === 'https://example.com/invoice.pdf'
                    && $dto->getExtractionTypes() === ['invoice_headers']
                    && is_string($dto->getExternalId())
                    && $dto->getExternalId() !== '';
            }))
            ->willReturn($this->processingResult('success'));

        $client = $this->client($documents);
        $result = $client->processDocument(
            new UrlSource('https://example.com/invoice.pdf'),
            ['invoice_headers'],
        );

        self::assertSame('success', (string) $result->getStatus());
        // No hand-rolled multipart submit happened.
        self::assertSame([], $this->httpHistory);
    }

    /**
     * Guard: the URL body has always used the spec's camelCase "externalId";
     * the backend reader that only read "external_id" was the bug, fixed
     * server-side. Runs the real generated DocumentApi so the serialized JSON
     * on the wire is what's checked, not the DTO.
     */
    public function testGuardUrlSubmitSerializesCallersExternalIdAsCamelCase(): void
    {
        $client = $this->client(null, submitResponses: [
            new Response(200, ['Content-Type' => 'application/json'], $this->resultJson('success')),
        ]);

        $client->processDocument(new UrlSource(self::SAMPLE_URL), ['invoice_headers'], ['externalId' => 'wire-url-42']);

        $body = $this->urlSubmitBody();
        self::assertSame('wire-url-42', $body['externalId'] ?? null);
        self::assertArrayNotHasKey('external_id', $body);
        self::assertSame(self::SAMPLE_URL, $body['url']);
        self::assertSame(['invoice_headers'], $body['extractionTypes']);
    }

    /** Guard: with no externalId the SDK generates one, sent under the same camelCase key. */
    public function testGuardUrlSubmitSerializesGeneratedExternalIdWhenOmitted(): void
    {
        $client = $this->client(null, submitResponses: [
            new Response(200, ['Content-Type' => 'application/json'], $this->resultJson('success')),
        ]);

        $client->processDocument(new UrlSource(self::SAMPLE_URL), ['invoice_headers']);

        $body = $this->urlSubmitBody();
        self::assertMatchesRegularExpression('/^php-sdk-[0-9a-f]{16}$/', $body['externalId'] ?? '');
        self::assertArrayNotHasKey('external_id', $body);
    }

    // ------------------------------------------------------------------
    // Malformed responses / bad input
    // ------------------------------------------------------------------

    /**
     * Regression: an exception serialized by 0.17.2 (no response properties)
     * unserializes without the constructor, and the getters then read
     * uninitialized typed properties and threw an Error.
     */
    public function testGeminaExceptionSerializedBy0172StillAnswersItsGetters(): void
    {
        // serialize(new GeminaException('saved by 0.17.2', 7)) with 0.17.2's class.
        $saved = "O:26:\"Gemina\\Sdk\\GeminaException\":7:{s:10:\"\0*\0message\";s:15:\"saved by 0.17.2\";s:17:\"\0Exception\0string\";s:0:\"\";s:7:\"\0*\0code\";i:7;s:7:\"\0*\0file\";s:12:\"/r12/gen.php\";s:7:\"\0*\0line\";i:3;s:16:\"\0Exception\0trace\";a:0:{}s:19:\"\0Exception\0previous\";N;}";
        $error = unserialize($saved);

        self::assertInstanceOf(GeminaException::class, $error);
        self::assertSame('saved by 0.17.2', $error->getMessage());
        self::assertNull($error->getHttpStatus());
        self::assertNull($error->getResponseBody());
    }

    public function testNonTerminalSubmitWithoutCorrelationIdThrowsGeminaException(): void
    {
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending', correlationId: null));

        $client = $this->client($documents);

        // An injected API returns only a result: submitDocument's rule 4,
        // with no response to carry.
        $this->expectException(GeminaException::class);
        $this->expectExceptionMessage('Malformed server response: a submit response with status "pending" has no meta.correlationId');
        $client->processDocument($this->urlSource(), ['invoice_headers']);
    }

    public function testEmptyExtractionTypesThrowsGeminaException(): void
    {
        $client = $this->client($this->mockDocuments());

        $this->expectException(GeminaException::class);
        $client->processDocument($this->tempInvoicePath(), []);
    }

    public function testMissingFileThrowsGeminaException(): void
    {
        $client = $this->client($this->mockDocuments());

        $this->expectException(GeminaException::class);
        $this->expectExceptionMessage('File not found');
        $client->processDocument('/no/such/file.png', ['invoice_headers']);
    }

    // ------------------------------------------------------------------
    // Contract §4 #9 — submitDocument (submit only)
    //
    // "New" tests cover behaviour submitDocument adds and fail without it
    // (the method does not exist before 0.18.0). "Guard" tests pin what
    // processDocument's submit already did; the submitDocument guards can
    // only run once the method exists.
    // ------------------------------------------------------------------

    private const ACCEPTED_CORRELATION_ID = '0b7c2a4e-58f1-4d0c-9a6e-2f4d8c1b3e57';

    private const ATTEMPT_ID = '6f1e9d2c-3b4a-4e5f-8a7b-9c0d1e2f3a4b';

    /** The API's accepted submit body (build_document_processing_accepted_response). */
    private const ACCEPTED_BODY = '{"status":"in_process","data":null,"errors":[],"meta":{"correlationId":"'
        . self::ACCEPTED_CORRELATION_ID . '","externalId":"' . self::ATTEMPT_ID . '"}}';

    private const ACCEPTED_META = ['correlationId' => self::ACCEPTED_CORRELATION_ID];

    /** The API's failed envelope (build_error_response). */
    private static function failedEnvelope(string $errorCode, string $description, ?array $meta = self::ACCEPTED_META): string
    {
        return json_encode([
            'status' => 'failed',
            'data' => null,
            'meta' => $meta,
            'errors' => [['error_code' => $errorCode, 'description' => $description]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, array{bool}> */
    public static function submitRoutes(): array
    {
        return ['file' => [false], 'url' => [true]];
    }

    /**
     * One submitDocument against $response, through the real generated
     * DocumentApi and the facade's Guzzle client: its result or what it threw.
     *
     * @param string[] $extractionTypes
     * @param array<string, mixed> $options
     */
    private function submitAgainst(
        Response $response,
        bool $url = false,
        array $extractionTypes = ['invoice_headers'],
        array $options = [],
    ): DocumentProcessingResultOutDTO|\Throwable {
        $client = $this->client(null, submitResponses: [$response]);
        try {
            return $client->submitDocument(
                $url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath(),
                $extractionTypes,
                $options,
            );
        } catch (\Throwable $e) {
            return $e; // the test asserts on whatever was thrown
        }
    }

    private static function json(int $status, string $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], $body);
    }

    /** The malformed-response GeminaException with this response, not the processing error. */
    private static function assertMalformed(mixed $outcome, int $status, string $body): GeminaException
    {
        self::assertSame(GeminaException::class, get_class($outcome));
        self::assertStringStartsWith('Malformed server response', $outcome->getMessage());
        self::assertSame($status, $outcome->getHttpStatus());
        self::assertSame($body, $outcome->getResponseBody());

        return $outcome;
    }

    public function testNewSubmitReturnsTheAcceptedBodyAfterExactlyTheSubmitPost(): void
    {
        $result = $this->submitAgainst(self::json(202, self::ACCEPTED_BODY));

        self::assertInstanceOf(DocumentProcessingResultOutDTO::class, $result);
        self::assertSame('in_process', (string) $result->getStatus());
        self::assertSame(self::ACCEPTED_CORRELATION_ID, $result->getMeta()->getCorrelationId());
        self::assertCount(1, $this->httpHistory);
        self::assertSame('POST', $this->httpHistory[0]['request']->getMethod());
        self::assertSame('https://api.example.invalid/api/v1/documents/requests', (string) $this->httpHistory[0]['request']->getUri());
    }

    public function testNewSubmitSendsTheExactExternalIdTypesEndUserTemplateAndAllSettings(): void
    {
        $templateId = '3f2c1d4e-5a6b-4c7d-8e9f-0a1b2c3d4e5f';
        $this->submitAgainst(self::json(202, self::ACCEPTED_BODY), false, ['custom_template', 'invoice_headers'], [
            'externalId' => self::ATTEMPT_ID,
            'endUserId' => 'end-user-7',
            'templateId' => $templateId,
            'modelType' => 'invictus',
            'thinking' => true,
            'evaluation' => false,
            'correction' => true,
            'includeCoordinates' => false,
        ]);

        $parts = $this->multipartParts($this->httpHistory[0]['request']);
        self::assertSame(['custom_template', 'invoice_headers'], $this->partValues($parts, 'extraction_types'));
        self::assertSame([self::ATTEMPT_ID], $this->partValues($parts, 'external_id'));
        self::assertSame(['end-user-7'], $this->partValues($parts, 'end_user_id'));
        self::assertSame([$templateId], $this->partValues($parts, 'template_id'));
        self::assertSame(['invictus'], $this->partValues($parts, 'model_type'));
        self::assertSame(['true'], $this->partValues($parts, 'thinking'));
        self::assertSame(['false'], $this->partValues($parts, 'evaluation'));
        self::assertSame(['true'], $this->partValues($parts, 'correction'));
        self::assertSame(['false'], $this->partValues($parts, 'include_coordinates'));
    }

    public function testNewSubmitUrlSourceGoesToTheWebRouteOnce(): void
    {
        $result = $this->submitAgainst(self::json(202, self::ACCEPTED_BODY), true, options: ['externalId' => self::ATTEMPT_ID]);

        self::assertSame(self::ACCEPTED_CORRELATION_ID, $result->getMeta()->getCorrelationId());
        self::assertSame(self::ATTEMPT_ID, $this->urlSubmitBody()['externalId']);
    }

    public function testNewSubmitRejectsAnEmptyTypeListBeforeAnyRequest(): void
    {
        $outcome = $this->submitAgainst(self::json(202, self::ACCEPTED_BODY), false, []);

        self::assertInstanceOf(GeminaException::class, $outcome);
        self::assertSame([], $this->httpHistory);
    }

    public function testNewSubmitNonTerminalWithoutCorrelationIdIsMalformed(): void
    {
        $body = '{"status":"in_process","data":null,"meta":{}}';
        self::assertMalformed($this->submitAgainst(self::json(202, $body)), 202, $body);
    }

    public function testNewSubmitTerminalSuccessWithoutCorrelationIdIsReturned(): void
    {
        $result = $this->submitAgainst(self::json(200, '{"status":"success","data":null,"meta":{}}'));
        self::assertSame('success', (string) $result->getStatus());
    }

    public function testNewSubmitUnknownStatusIsReturnedWithACorrelationIdAndMalformedWithout(): void
    {
        $withId = json_encode(['status' => 'queued_for_review', 'data' => null, 'meta' => self::ACCEPTED_META], JSON_THROW_ON_ERROR);
        $withoutId = '{"status":"queued_for_review","data":null,"meta":{}}';

        $result = $this->submitAgainst(self::json(202, $withId));
        self::assertSame('unknown_default_open_api', (string) $result->getStatus());
        self::assertSame(self::ACCEPTED_CORRELATION_ID, $result->getMeta()->getCorrelationId());
        self::assertMalformed($this->submitAgainst(self::json(202, $withoutId)), 202, $withoutId);
    }

    #[DataProvider('submitRoutes')]
    public function testNew200FailedRaisesTheProcessingErrorWithItsResponse(bool $url): void
    {
        $body = self::failedEnvelope('PROCESSING_ERROR', 'unreadable document');
        $error = $this->submitAgainst(self::json(200, $body), $url);

        self::assertInstanceOf(GeminaProcessingException::class, $error);
        self::assertSame(200, $error->getHttpStatus());
        self::assertSame($body, $error->getResponseBody());
        self::assertSame('PROCESSING_ERROR', $error->getResult()->getErrors()[0]['error_code']);
    }

    public function testNewSubmit409And500WithTheSameCorrelationIdDifferByErrorCode(): void
    {
        $conflict = $this->submitAgainst(self::json(409, self::failedEnvelope('CONFLICT_ERROR', 'This attempt was already submitted')));
        $server = $this->submitAgainst(self::json(500, self::failedEnvelope('INTERNAL_ERROR', 'Extraction engine unavailable')));

        self::assertInstanceOf(GeminaProcessingException::class, $conflict);
        self::assertInstanceOf(GeminaProcessingException::class, $server);
        self::assertSame('CONFLICT_ERROR', $conflict->getResult()->getErrors()[0]['error_code']);
        self::assertSame('INTERNAL_ERROR', $server->getResult()->getErrors()[0]['error_code']);
        self::assertSame('This attempt was already submitted', $conflict->getResult()->getErrors()[0]['description']);
        self::assertSame('Extraction engine unavailable', $server->getResult()->getErrors()[0]['description']);
        self::assertSame(self::ACCEPTED_CORRELATION_ID, $conflict->getResult()->getMeta()->getCorrelationId());
        self::assertSame(self::ACCEPTED_CORRELATION_ID, $server->getResult()->getMeta()->getCorrelationId());
        self::assertSame([409, 500], [$conflict->getHttpStatus(), $server->getHttpStatus()]);
    }

    /**
     * Regression: processDocument's mapper deserializes through the generated
     * model, whose meta setter refuses null, so the API's 409 envelope (a
     * guided upload with the wrong types) stayed an ApiException.
     */
    #[DataProvider('submitRoutes')]
    public function testNew409WithDataAndMetaNullRaisesTheProcessingError(bool $url): void
    {
        $body = self::failedEnvelope('CONFLICT_ERROR', 'extraction types do not match the guide', null);
        $error = $this->submitAgainst(self::json(409, $body), $url);

        self::assertInstanceOf(GeminaProcessingException::class, $error);
        self::assertSame(409, $error->getHttpStatus());
        self::assertSame($body, $error->getResponseBody());
        self::assertSame('failed', (string) $error->getResult()->getStatus());
        self::assertNull($error->getResult()->getData());
        self::assertNull($error->getResult()->getMeta()->getCorrelationId());
        self::assertSame(
            [['error_code' => 'CONFLICT_ERROR', 'description' => 'extraction types do not match the guide']],
            $error->getResult()->getErrors(),
        );
    }

    public function testNewSubmitFailedEnvelopeWithoutADataKeyHasATypedResult(): void
    {
        $body = '{"status":"failed","meta":{},"errors":[{"description":"failed"}]}';
        $error = $this->submitAgainst(self::json(500, $body));

        self::assertInstanceOf(GeminaProcessingException::class, $error);
        self::assertNull($error->getResult()->getData());
        self::assertSame([['description' => 'failed']], $error->getResult()->getErrors());
        self::assertSame($body, $error->getResponseBody());
    }

    /**
     * The plan lists this vector as a malformed-response error. PHP's model
     * reads a correlation id as a string without checking its form, so the
     * typed result is built and the processing error stands (contract §2,
     * rule 1); see the task 5 report.
     */
    public function testNewSubmitNonUuidCorrelationIdIsKeptAsSent(): void
    {
        $body = self::failedEnvelope('INTERNAL_ERROR', 'boom', ['correlationId' => 'not-a-uuid']);
        $error = $this->submitAgainst(self::json(500, $body));

        self::assertInstanceOf(GeminaProcessingException::class, $error);
        self::assertSame('not-a-uuid', $error->getResult()->getMeta()->getCorrelationId());
        self::assertSame([500, $body], [$error->getHttpStatus(), $error->getResponseBody()]);
    }

    public function testNewSubmit2xxResultTheModelRejectsIsMalformed(): void
    {
        $body = '{"status":5,"data":null,"meta":{}}';
        $error = self::assertMalformed($this->submitAgainst(self::json(202, $body)), 202, $body);
        self::assertInstanceOf(\InvalidArgumentException::class, $error->getPrevious());
    }

    #[DataProvider('submitRoutes')]
    public function testGuardSubmitFastApi422DetailKeepsTheApiException(bool $url): void
    {
        $body = '{"detail":[{"loc":["body","extraction_types",0],"msg":"bad","type":"enum"}]}';
        $error = $this->submitAgainst(self::json(422, $body), $url);

        self::assertInstanceOf(ApiException::class, $error);
        self::assertSame(422, $error->getCode());
        self::assertSame($body, $error->getResponseBody());
        self::assertSame(['application/json'], $error->getResponseHeaders()['Content-Type']);
        // Regression: the typed validation error the generated call attaches was missing.
        self::assertInstanceOf(HTTPValidationError::class, $error->getResponseObject());
        self::assertSame('bad', $error->getResponseObject()->getDetail()[0]->getMsg());
    }

    /** @return array<string, array{string}> */
    public static function failedBodiesWithoutAnErrorsListOfObjects(): array
    {
        return [
            'errors object' => ['{"status":"failed","errors":{}}'],
            'errors strings' => ['{"status":"failed","errors":["upstream unavailable"]}'],
        ];
    }

    #[DataProvider('failedBodiesWithoutAnErrorsListOfObjects')]
    public function testNewSubmit500FailedWithoutAnErrorsListOfObjectsKeepsTheApiException(string $body): void
    {
        $error = $this->submitAgainst(self::json(500, $body));

        self::assertInstanceOf(ApiException::class, $error);
        self::assertSame(500, $error->getCode());
        self::assertSame($body, $error->getResponseBody());
    }

    public function testNewSubmit200FailedWithStringErrorsIsMalformed(): void
    {
        $body = '{"status":"failed","data":null,"meta":{},"errors":["upstream unavailable"]}';
        self::assertMalformed($this->submitAgainst(self::json(200, $body)), 200, $body);
    }

    public function testNewSubmit2xxBodyThatIsNotAJsonObjectIsMalformed(): void
    {
        self::assertMalformed($this->submitAgainst(self::json(200, '<html>gateway</html>')), 200, '<html>gateway</html>');
    }

    #[DataProvider('submitRoutes')]
    public function testGuardSubmit307WithoutLocationRaisesTheApiException(bool $url): void
    {
        $error = $this->submitAgainst(new Response(307), $url);

        self::assertInstanceOf(ApiException::class, $error);
        self::assertSame(307, $error->getCode());
    }

    public function testNewSubmitFailureWithoutADescriptionExposesItsStatusAndExactBody(): void
    {
        // Spacing and key order as sent, so only the raw text can match.
        $body500 = '{ "status": "failed", "errors": [ { "error_code": "INTERNAL_ERROR" } ], "meta": null }';
        $body200 = '{"errors":[{}],"status":"failed","data":null}';
        $on500 = $this->submitAgainst(self::json(500, $body500));
        $on200 = $this->submitAgainst(self::json(200, $body200));

        self::assertInstanceOf(GeminaProcessingException::class, $on500);
        self::assertInstanceOf(GeminaProcessingException::class, $on200);
        self::assertSame([500, $body500], [$on500->getHttpStatus(), $on500->getResponseBody()]);
        self::assertSame([200, $body200], [$on200->getHttpStatus(), $on200->getResponseBody()]);
    }

    /**
     * Guard: a slow submit, then a deadline that passes before the first poll:
     * the timeout carries the accepted result, and nothing was polled.
     */
    public function testGuardProcessDocumentTimeoutBeforeTheFirstPollKeepsTheAcceptedResult(): void
    {
        $accepted = $this->processingResult('in_process', self::ACCEPTED_CORRELATION_ID);
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturnCallback(static function () use ($accepted): DocumentProcessingResultOutDTO {
                usleep(50_000);

                return $accepted;
            });
        $documents->expects(self::never())->method('getDocumentProcessingResultByCorrelationId');

        $client = $this->client($documents);
        try {
            $client->processDocument($this->urlSource(), ['invoice_headers'], ['timeoutSeconds' => 0]);
            self::fail('Expected GeminaTimeoutException');
        } catch (GeminaTimeoutException $e) {
            self::assertSame(self::ACCEPTED_CORRELATION_ID, $e->getCorrelationId());
            self::assertSame($accepted, $e->getLastResult());
        }
        self::assertSame([], $this->sleeps);
    }

    // ------------------------------------------------------------------
    // sendRaw — the response exactly as sent
    // ------------------------------------------------------------------

    /**
     * A 409 is returned, not thrown (http_errors off), with its body byte for
     * byte: the typed models read an empty object back as [] and a number
     * too big for an int as a float.
     */
    public function testSendRawReturnsA409WithItsExactBody(): void
    {
        $body = '{"status":"failed","data":{"values":{}},"errors":[],'
            . '"meta":{"correlationId":"corr-409","above2pow53":9007199254740993,"aboveInt64":12345678901234567890123}}';
        $mock = new MockHandler([new Response(409, ['Content-Type' => 'application/json'], $body)]);
        $client = $this->rawClient($mock);

        $request = $client->documents()->resumeTutorialRequestRequest('attempt-1');
        $response = $client->sendRaw($request);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame($body, (string) $response->getBody());
        self::assertSame('POST', $mock->getLastRequest()->getMethod());
        self::assertSame(
            'https://api.example.invalid/api/v1/documents/tutorials/attempt-1/resume',
            (string) $mock->getLastRequest()->getUri(),
        );
        self::assertFalse($mock->getLastOptions()['http_errors']);
    }

    /** Regression: Guzzle followed the redirect, so the 307 itself was never returned. */
    public function testSendRawReturnsA307WithoutFollowingIt(): void
    {
        $mock = new MockHandler([
            new Response(307, ['Location' => 'https://api.example.invalid/elsewhere']),
            new Response(200, ['Content-Type' => 'application/json'], '{}'),
        ]);
        $client = $this->rawClient($mock);

        $response = $client->sendRaw($client->documents()->resumeTutorialRequestRequest('attempt-1'));

        self::assertSame(307, $response->getStatusCode());
        self::assertSame(['https://api.example.invalid/elsewhere'], $response->getHeader('Location'));
        self::assertCount(1, $mock, 'the redirect must not be followed');
    }

    /**
     * sendRaw adds the options a generated call sends with (client
     * certificate, private key, debug stream), from the same Configuration.
     */
    public function testSendRawSendsWithTheGeneratedCallsOptions(): void
    {
        $debugFile = tempnam(sys_get_temp_dir(), 'gemina-sdk-debug-');
        try {
            $mock = new MockHandler([
                new Response(200, ['Content-Type' => 'application/json'], $this->resultJson('success')),
                new Response(409, ['Content-Type' => 'application/json'], '{}'),
            ]);
            $client = $this->rawClient($mock);
            $config = $client->getConfiguration();
            $config->setCertFile('/certs/client.pem');
            $config->setKeyFile('/certs/client.key');
            $config->setDebug(true);
            $config->setDebugFile($debugFile);

            $client->documents()->getDocumentProcessingResultByCorrelationId(self::CORRELATION_ID);
            $generated = $mock->getLastOptions();
            $client->sendRaw($client->documents()->getDocumentProcessingResultByCorrelationIdRequest(self::CORRELATION_ID));
            $raw = $mock->getLastOptions();

            foreach ([[$generated, true], [$raw, false]] as [$options, $httpErrors]) {
                self::assertSame('/certs/client.pem', $options['cert']);
                self::assertSame('/certs/client.key', $options['ssl_key']);
                self::assertSame($debugFile, stream_get_meta_data($options['debug'])['uri']);
                self::assertSame($httpErrors, $options['http_errors']);
            }
        } finally {
            unlink($debugFile);
        }
    }

    /**
     * Defect: the hand-built file submit sent with no options, so
     * processDocument ignored the Configuration's client certificate, key
     * and debug settings that every generated call honours.
     */
    public function testFileSubmitSendsWithTheConfiguredSendOptions(): void
    {
        $debugFile = tempnam(sys_get_temp_dir(), 'gemina-sdk-debug-');
        try {
            $mock = new MockHandler([
                new Response(200, ['Content-Type' => 'application/json'], $this->resultJson('success')),
            ]);
            $client = $this->rawClient($mock);
            $config = $client->getConfiguration();
            $config->setCertFile('/certs/client.pem');
            $config->setKeyFile('/certs/client.key');
            $config->setDebug(true);
            $config->setDebugFile($debugFile);

            $client->processDocument($this->tempInvoicePath(), ['invoice_headers']);

            self::assertSame('/api/v1/documents/requests', $mock->getLastRequest()->getUri()->getPath());
            $options = $mock->getLastOptions();
            self::assertSame('/certs/client.pem', $options['cert'] ?? null);
            self::assertSame('/certs/client.key', $options['ssl_key'] ?? null);
            self::assertArrayHasKey('debug', $options);
            self::assertSame($debugFile, stream_get_meta_data($options['debug'])['uri']);
        } finally {
            unlink($debugFile);
        }
    }

    /** With no response to return, sendRaw raises ApiException, as a generated call does. */
    public function testSendRawRaisesApiExceptionWhenNoResponseArrives(): void
    {
        $mock = new MockHandler([
            static fn (RequestInterface $request) => throw new ConnectException('connection refused', $request),
        ]);
        $client = $this->rawClient($mock);

        try {
            $client->sendRaw($client->documents()->resumeTutorialRequestRequest('attempt-1'));
            self::fail('expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(0, $e->getCode());
            self::assertStringContainsString('connection refused', $e->getMessage());
            self::assertNull($e->getResponseBody());
        }
    }

    // ------------------------------------------------------------------
    // processDocument's failed submit reads like submitDocument's (0.19.0)
    // ------------------------------------------------------------------

    /**
     * submitDocument chains the native ApiException for a failed envelope on
     * an HTTP error, as processDocument does (both read the submit with one
     * rule); a 2xx envelope has none to chain.
     */
    #[DataProvider('submitRoutes')]
    public function testSubmitDocumentFailedEnvelopeOnAnHttpErrorChainsTheApiException(bool $url): void
    {
        $body = self::failedEnvelope('CONFLICT_ERROR', 'extraction types do not match the guide', null);
        $error = $this->submitAgainst(self::json(409, $body), $url);

        self::assertInstanceOf(GeminaProcessingException::class, $error);
        self::assertSame(409, $error->getHttpStatus());
        $native = $error->getPrevious();
        self::assertInstanceOf(ApiException::class, $native);
        self::assertSame(409, $native->getCode());
        self::assertSame($body, $native->getResponseBody());
        self::assertSame(['application/json'], $native->getResponseHeaders()['Content-Type']);

        $accepted = $this->submitAgainst(self::json(200, self::failedEnvelope('PROCESSING_ERROR', 'unreadable document')), $url);
        self::assertInstanceOf(GeminaProcessingException::class, $accepted);
        self::assertNull($accepted->getPrevious());
    }

    /**
     * An injected apis['documents'] URL submit is called as it is, so its
     * typed call raises the ApiException before the facade sees a response:
     * processDocument still reads that error's body by the submit rule (the
     * envelope is the processing error, chaining it) and rethrows any other
     * error unchanged.
     */
    public function testProcessDocumentInjectedUrlSubmitErrorReadsByTheSubmitRule(): void
    {
        $body = self::failedEnvelope('CONFLICT_ERROR', 'extraction types do not match the guide', null);
        $conflict = new ApiException('[409] Client error', 409, ['Content-Type' => ['application/json']], $body);
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')->willThrowException($conflict);
        $documents->expects(self::never())->method('getDocumentProcessingResultByCorrelationId');

        try {
            $this->client($documents)->processDocument($this->urlSource(), ['invoice_headers']);
            self::fail('Expected GeminaProcessingException');
        } catch (GeminaProcessingException $e) {
            self::assertSame(409, $e->getHttpStatus());
            self::assertSame($body, $e->getResponseBody());
            self::assertSame($conflict, $e->getPrevious());
        }

        $invalid = new ApiException('[422] Client error', 422, [], '{"detail":[]}');
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')->willThrowException($invalid);
        try {
            $this->client($documents)->processDocument($this->urlSource(), ['invoice_headers']);
            self::fail('Expected the ApiException');
        } catch (ApiException $e) {
            self::assertSame($invalid, $e);
        }
        self::assertSame([], $this->httpHistory);
    }

    /** @return array<string, array{string, bool}> */
    public static function submitHelpersAndRoutes(): array
    {
        return [
            'processDocument, file' => ['processDocument', false],
            'processDocument, url' => ['processDocument', true],
            'submitDocument, file' => ['submitDocument', false],
            'submitDocument, url' => ['submitDocument', true],
        ];
    }

    /**
     * Regression (2b7a2bc): a Guzzle handler that throws RequestException
     * with the API's failed envelope reaches the facade as the ApiException
     * send() builds, before any response is read; processDocument lost the
     * catch that read it. Both helpers read that ApiException's body by the
     * submit rule: the envelope is the processing error, chaining it; any
     * other body rethrows it.
     */
    #[DataProvider('submitHelpersAndRoutes')]
    public function testSubmitHandlerThrowingTheFailedEnvelopeRaisesTheProcessingError(string $helper, bool $url): void
    {
        $body = self::failedEnvelope('CONFLICT_ERROR', 'extraction types do not match the guide', null);
        $error = $this->submitThrowing(self::json(409, $body), $helper, $url);

        self::assertInstanceOf(GeminaProcessingException::class, $error);
        self::assertSame(409, $error->getHttpStatus());
        self::assertSame($body, $error->getResponseBody());
        $native = $error->getPrevious();
        self::assertInstanceOf(ApiException::class, $native);
        self::assertSame(409, $native->getCode());
        self::assertSame($body, $native->getResponseBody());
        self::assertStringContainsString('handler conflict', $native->getMessage());
        self::assertCount(1, $this->httpHistory);
        self::assertSame([], $this->sleeps);

        $other = '{"detail":"conflict"}';
        $error = $this->submitThrowing(self::json(409, $other), $helper, $url);
        self::assertSame(ApiException::class, get_class($error));
        self::assertSame(409, $error->getCode());
        self::assertSame($other, $error->getResponseBody());
        self::assertStringContainsString('handler conflict', $error->getMessage());
        self::assertNull($error->getPrevious());
    }

    /** One $helper submit whose handler rejects with a RequestException carrying $response: what it threw. */
    private function submitThrowing(Response $response, string $helper, bool $url): mixed
    {
        $client = $this->client(null, submitResponses: [
            static fn (RequestInterface $request) => Create::rejectionFor(new RequestException('handler conflict', $request, $response)),
        ]);
        $source = $url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath();
        try {
            return $helper === 'processDocument'
                ? $client->processDocument($source, ['invoice_headers'])
                : $client->submitDocument($source, ['invoice_headers']);
        } catch (\Throwable $e) {
            return $e; // the test asserts on whatever was thrown
        }
    }

    /**
     * Regression: processDocument read its failed submit through the result
     * model alone, so the processing error lost the response (status, body)
     * and the native ApiException.
     */
    #[DataProvider('submitRoutes')]
    public function testProcessDocument409WithDataAndMetaNullRaisesTheProcessingErrorWithItsResponse(bool $url): void
    {
        $body = self::failedEnvelope('CONFLICT_ERROR', 'extraction types do not match the guide', null);
        $documents = $url ? null : $this->mockDocuments();
        $client = $this->client($documents, submitResponses: [self::json(409, $body)]);

        try {
            $client->processDocument($url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected GeminaProcessingException');
        } catch (GeminaProcessingException $e) {
            self::assertSame(409, $e->getHttpStatus());
            self::assertSame($body, $e->getResponseBody());
            self::assertNull($e->getResult()->getMeta()->getCorrelationId());
            self::assertSame(
                [['error_code' => 'CONFLICT_ERROR', 'description' => 'extraction types do not match the guide']],
                $e->getResult()->getErrors(),
            );
            $native = $e->getPrevious();
            self::assertInstanceOf(ApiException::class, $native);
            self::assertSame(409, $native->getCode());
            self::assertSame($body, $native->getResponseBody());
        }
        self::assertCount(1, $this->httpHistory);
        self::assertSame([], $this->sleeps);
    }

    /** @return array<string, array{string}> */
    public static function failedBodiesThatAreNotTheEnvelope(): array
    {
        return [
            'errors is an object' => ['{"status":"failed","data":null,"meta":null,"errors":{}}'],
            'errors holds strings' => ['{"status":"failed","data":null,"meta":{"correlationId":"corr-123"},"errors":["upstream unavailable"]}'],
        ];
    }

    /**
     * A failed body whose errors is not a list of objects is not the API's
     * envelope: submitDocument keeps the ApiException for it, and so does
     * processDocument.
     */
    #[DataProvider('failedBodiesThatAreNotTheEnvelope')]
    public function testProcessDocumentFailedSubmitWithoutAnErrorsListOfObjectsKeepsTheApiException(string $body): void
    {
        $client = $this->client($this->mockDocuments(), submitResponses: [self::json(500, $body)]);

        try {
            $client->processDocument($this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(500, $e->getCode());
            self::assertSame($body, $e->getResponseBody());
        }
    }

    // ------------------------------------------------------------------
    // waitForProcessingResult (0.19.0)
    // ------------------------------------------------------------------

    public function testWaitForProcessingResultPollsTheSavedIdUntilSuccessWithoutSubmitting(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::never())->method('createWebDocumentProcessingRequest');
        $documents->expects(self::exactly(3))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->with(self::CORRELATION_ID)
            ->willReturnOnConsecutiveCalls(
                $this->processingResult('pending'),
                $this->processingResult('in_process'),
                $this->processingResult('success'),
            );
        $client = $this->client($documents);

        $result = $client->waitForProcessingResult(self::CORRELATION_ID);

        self::assertSame('success', (string) $result->getStatus());
        self::assertEqualsWithDelta([2.0, 3.0, 4.5], $this->sleeps, 1e-9);
        self::assertSame([], $this->httpHistory);
    }

    public function testWaitForProcessingResultRaisesTheProcessingErrorForAFailedResultServedAs500(): void
    {
        $failedBody = $this->resultJson('failed');
        $documents = $this->mockDocuments();
        $documents->expects(self::once())
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willThrowException(new ApiException('[500] Server error', 500, [], $failedBody));
        $client = $this->client($documents);

        $this->expectException(GeminaProcessingException::class);
        $client->waitForProcessingResult(self::CORRELATION_ID);
    }

    public function testWaitForProcessingResultTimeoutCarriesTheIdAndTheLastPolledResult(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::exactly(3))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willReturn($this->processingResult('in_process'));
        $client = $this->client($documents);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID, ['timeoutSeconds' => 10.0]);
            self::fail('Expected GeminaTimeoutException');
        } catch (GeminaTimeoutException $e) {
            self::assertSame(self::CORRELATION_ID, $e->getCorrelationId());
            self::assertSame('in_process', (string) $e->getLastResult()?->getStatus());
        }
        // 2.0 + 3.0 + 4.5 = 9.5: the 4th wait is cut to the 0.5 left, then no poll.
        self::assertEqualsWithDelta([2.0, 3.0, 4.5, 0.5], $this->sleeps, 0.05);
    }

    public function testWaitForProcessingResultTimeoutBeforeAnyPollHasNoLastResult(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::never())->method('getDocumentProcessingResultByCorrelationId');
        $client = $this->client($documents);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID, ['timeoutSeconds' => 0.0]);
            self::fail('Expected GeminaTimeoutException');
        } catch (GeminaTimeoutException $e) {
            self::assertSame(self::CORRELATION_ID, $e->getCorrelationId());
            self::assertNull($e->getLastResult());
        }
    }

    public function testWaitForProcessingResultRetriesTransientPollErrors(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::exactly(3))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnOnConsecutiveCalls(
                self::throwException(new ApiException('[503] blip', 503, [], 'upstream connect error')),
                self::throwException(new ApiException('[502] blip', 502, [], '')),
                $this->processingResult('partial'),
            );
        $client = $this->client($documents);

        self::assertSame('partial', (string) $client->waitForProcessingResult(self::CORRELATION_ID)->getStatus());
    }

    /**
     * Pins a known cross-SDK difference (contract §2 "One wait schedule"): a
     * poll failure is each SDK's own, in PHP the generated ApiException. A 200
     * the result model can't read raises the model's error (the
     * ObjectSerializer's InvalidArgumentException, unwrapped), which is not
     * one, so it ends the wait after one poll. C# retries the same body as a
     * transient failure.
     */
    public function testWaitForProcessingResultKnownDifferenceAnUnreadable200PollBodyEndsTheWaitAtOnce(): void
    {
        $unreadable = '{"status":"success","errors":[],"meta":{"correlationId":"' . self::CORRELATION_ID . '"},'
            . '"data":{"extractions":1}}';
        $client = $this->client(null, submitResponses: [
            self::json(200, $unreadable),
            self::json(200, $this->resultJson('success')),
        ]);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID);
            self::fail('Expected the decoder error');
        } catch (\InvalidArgumentException $e) {
            self::assertSame("Invalid array '\\Gemina\\Sdk\\Model\\ExtractionProcessingResultOutDTO[]'", $e->getMessage());
            self::assertNull($e->getPrevious());
        }
        self::assertCount(1, $this->httpHistory, 'one poll; the queued success is never fetched');
        self::assertEqualsWithDelta([2.0], $this->sleeps, 1e-9);
    }

    // ------------------------------------------------------------------
    // waitForIndexingReady (0.19.0)
    // ------------------------------------------------------------------

    private const QUERY_URL = 'https://api.example.invalid/api/v1/retrieval/query';

    private static function queryReply(?string $state): Response
    {
        $meta = ['mode' => 'structured', 'count' => 1, 'skip' => 0, 'limit' => 1];
        if ($state !== null) {
            $meta['indexingReady'] = $state === 'ready';
            $meta['indexingState'] = $state;
        }

        return self::json(200, json_encode(['items' => [], 'meta' => $meta], JSON_THROW_ON_ERROR));
    }

    /**
     * The JSON body of the request at $index, which must be a retrieval query.
     * The generated model also sends skip, sortMethod and topK at the API's
     * own defaults.
     *
     * @return array<string, mixed>
     */
    private function queryBody(int $index): array
    {
        $request = $this->httpHistory[$index]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame(self::QUERY_URL, (string) $request->getUri());

        return json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function indexingError(callable $wait): \Gemina\Sdk\GeminaIndexingException
    {
        try {
            $wait();
        } catch (\Gemina\Sdk\GeminaIndexingException $e) {
            return $e;
        }
        self::fail('Expected GeminaIndexingException');
    }

    public function testWaitForIndexingReadyQueriesTheExactScopeUntilReady(): void
    {
        $client = $this->client(null, submitResponses: [
            self::queryReply('preparing'),
            self::queryReply('preparing'),
            self::queryReply('ready'),
        ]);

        $meta = $client->waitForIndexingReady('inv-42', 'user-7');

        self::assertInstanceOf(\Gemina\Sdk\Model\QueryMetaDTO::class, $meta);
        self::assertSame('ready', $meta->getIndexingState());
        self::assertTrue($meta->getIndexingReady());
        self::assertEqualsWithDelta([2.0, 3.0, 4.5], $this->sleeps, 1e-9);
        self::assertCount(3, $this->httpHistory);
        foreach ([0, 1, 2] as $index) {
            self::assertSame(
                ['filters' => ['endUserId' => 'user-7', 'externalId' => 'inv-42'], 'limit' => 1, 'mode' => 'structured', 'skip' => 0, 'sortMethod' => 'desc', 'topK' => 10],
                $this->sortedKeys($this->queryBody($index)),
            );
        }
    }

    public function testWaitForIndexingReadyLeavesEndUserIdOutForAPinnedToken(): void
    {
        $client = $this->client(null, submitResponses: [self::queryReply('ready')]);

        $client->waitForIndexingReady('inv-42');

        self::assertSame(
            ['filters' => ['externalId' => 'inv-42'], 'limit' => 1, 'mode' => 'structured', 'skip' => 0, 'sortMethod' => 'desc', 'topK' => 10],
            $this->sortedKeys($this->queryBody(0)),
        );
    }

    public function testWaitForIndexingReadyRaisesUnavailableAtOnce(): void
    {
        $client = $this->client(null, submitResponses: [self::queryReply('unavailable'), self::queryReply('ready')]);

        $error = $this->indexingError(fn () => $client->waitForIndexingReady('inv-42', 'user-7'));

        self::assertSame(\Gemina\Sdk\GeminaIndexingReason::UNAVAILABLE, $error->getReason());
        self::assertSame('inv-42', $error->getExternalId());
        self::assertSame('user-7', $error->getEndUserId());
        self::assertSame('unavailable', $error->getLastMeta()?->getIndexingState());
        self::assertStringContainsString('inv-42', $error->getMessage());
        self::assertCount(1, $this->httpHistory);
    }

    public function testWaitForIndexingReadyWithoutAStateRaisesNoStateAtOnce(): void
    {
        $client = $this->client(null, submitResponses: [self::queryReply(null), self::queryReply('ready')]);

        $error = $this->indexingError(fn () => $client->waitForIndexingReady('inv-42'));

        self::assertSame(\Gemina\Sdk\GeminaIndexingReason::NO_STATE, $error->getReason());
        self::assertNull($error->getEndUserId());
        self::assertNotNull($error->getLastMeta());
        self::assertStringContainsString('endUserId', $error->getMessage());
        self::assertCount(1, $this->httpHistory);
    }

    public function testWaitForIndexingReadyWithAStateItDoesNotKnowRaisesUnknownStateAtOnce(): void
    {
        $client = $this->client(null, submitResponses: [self::queryReply('archived'), self::queryReply('ready')]);

        $error = $this->indexingError(fn () => $client->waitForIndexingReady('inv-42', 'user-7'));

        self::assertSame(\Gemina\Sdk\GeminaIndexingReason::UNKNOWN_STATE, $error->getReason());
        self::assertCount(1, $this->httpHistory);
    }

    public function testWaitForIndexingReadyTimeoutNamesTheScopeAndKeepsTheLastMeta(): void
    {
        $client = $this->client(null, submitResponses: array_fill(0, 4, self::queryReply('preparing')));

        $error = $this->indexingError(
            fn () => $client->waitForIndexingReady('inv-42', 'user-7', ['timeoutSeconds' => 10.0]),
        );

        self::assertSame(\Gemina\Sdk\GeminaIndexingReason::TIMEOUT, $error->getReason());
        self::assertSame('inv-42', $error->getExternalId());
        self::assertSame('user-7', $error->getEndUserId());
        self::assertSame('preparing', $error->getLastMeta()?->getIndexingState());
        self::assertStringContainsString('inv-42', $error->getMessage());
        self::assertStringContainsString('user-7', $error->getMessage());
        // 2.0 + 3.0 + 4.5 = 9.5 after the 3rd query: the 4th wait is cut to
        // the 0.5 left, less the real time the queries took, and no query
        // goes out after the deadline.
        self::assertEqualsWithDelta([2.0, 3.0, 4.5, 0.5], $this->sleeps, 0.05);
        self::assertCount(3, $this->httpHistory);
        // Each query is bounded by the budget left when it is sent.
        self::assertEqualsWithDelta(
            [8.0, 5.0, 0.5],
            array_map(static fn (array $entry): mixed => $entry['options']['timeout'] ?? null, $this->httpHistory),
            0.05,
        );
    }

    public function testWaitForIndexingReadyRetriesATransientQueryFailure(): void
    {
        $client = $this->client(null, submitResponses: [
            new Response(503, ['Content-Type' => 'text/plain'], 'upstream connect error'),
            self::queryReply('ready'),
        ]);

        self::assertSame('ready', $client->waitForIndexingReady('inv-42', 'user-7')->getIndexingState());
        self::assertCount(2, $this->httpHistory);
    }

    public function testWaitForIndexingReadyRejectsAnEmptyExternalIdBeforeAnyRequest(): void
    {
        $client = $this->client(null);

        try {
            $client->waitForIndexingReady('', 'user-7');
            self::fail('Expected GeminaException');
        } catch (GeminaException $e) {
            self::assertStringContainsString('externalId', $e->getMessage());
        }
        self::assertSame([], $this->httpHistory);
        self::assertSame([], $this->sleeps);
    }

    // ------------------------------------------------------------------
    // One deadline for every wait (0.19.0 review): a wait is cut to the
    // budget left, nothing is sent after the deadline, and time spent in a
    // request counts
    // ------------------------------------------------------------------

    public function testAFirstWaitLongerThanTheTimeoutIsCutToItAndNothingIsPolled(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::never())->method('getDocumentProcessingResultByCorrelationId');
        $client = $this->client($documents);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID, ['timeoutSeconds' => 1.0, 'initialIntervalSeconds' => 2.0]);
            self::fail('Expected GeminaTimeoutException');
        } catch (GeminaTimeoutException $e) {
            self::assertNull($e->getLastResult());
        }
        self::assertCount(1, $this->sleeps);
        self::assertEqualsWithDelta(1.0, $this->sleeps[0], 1e-3);
    }

    public function testAFirstWaitLongerThanTheTimeoutSendsNoReadinessQuery(): void
    {
        $client = $this->client(null, submitResponses: [self::queryReply('ready')]);

        $error = $this->indexingError(
            fn () => $client->waitForIndexingReady('inv-42', 'user-7', ['timeoutSeconds' => 1.0, 'initialIntervalSeconds' => 2.0]),
        );

        self::assertSame(\Gemina\Sdk\GeminaIndexingReason::TIMEOUT, $error->getReason());
        self::assertNull($error->getLastMeta());
        self::assertSame([], $this->httpHistory);
        self::assertCount(1, $this->sleeps);
        self::assertEqualsWithDelta(1.0, $this->sleeps[0], 1e-3);
    }

    /** The generated poll can't be bounded, but the time it took counts: no poll after it. */
    public function testAPollThatOutlastsTheDeadlineIsTheLastOne(): void
    {
        $documents = $this->mockDocuments();
        $documents->expects(self::once())
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnCallback(function (): DocumentProcessingResultOutDTO {
                usleep(400_000);

                return $this->processingResult('in_process');
            });
        $client = $this->client($documents);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID, ['timeoutSeconds' => 0.3, 'initialIntervalSeconds' => 0.1]);
            self::fail('Expected GeminaTimeoutException');
        } catch (GeminaTimeoutException $e) {
            self::assertSame('in_process', (string) $e->getLastResult()?->getStatus());
        }
        self::assertEqualsWithDelta([0.1], $this->sleeps, 1e-9);
    }

    public function testASlowReadinessQueryIsBoundedByTheBudgetAndIsTheLastOne(): void
    {
        $client = $this->client(null, submitResponses: [
            static function (): Response {
                usleep(400_000);

                return self::queryReply('preparing');
            },
            self::queryReply('ready'),
        ]);

        $error = $this->indexingError(
            fn () => $client->waitForIndexingReady('inv-42', 'user-7', ['timeoutSeconds' => 0.3, 'initialIntervalSeconds' => 0.1]),
        );

        self::assertSame(\Gemina\Sdk\GeminaIndexingReason::TIMEOUT, $error->getReason());
        self::assertSame('preparing', $error->getLastMeta()?->getIndexingState());
        self::assertCount(1, $this->httpHistory);
        self::assertEqualsWithDelta([0.1], $this->sleeps, 1e-9);
        // Guzzle's timeout: the 0.2 s the first wait left of the budget.
        self::assertEqualsWithDelta(0.2, $this->httpHistory[0]['options']['timeout'] ?? null, 0.05);
    }

    /** The budget never lengthens a shorter timeout set on the caller's Guzzle client. */
    public function testTheReadinessQueryKeepsAShorterTimeoutSetOnTheClient(): void
    {
        $client = $this->client(null, submitResponses: [self::queryReply('ready')], clientConfig: ['timeout' => 1.5]);

        $client->waitForIndexingReady('inv-42', 'user-7');

        self::assertSame(1.5, $this->httpHistory[0]['options']['timeout'] ?? null);
    }

    /**
     * A failed attempt that ends past the deadline (a poll cut off by the
     * budget, say) is the timeout, even as the third failure in a row.
     *
     * Pins a known cross-SDK difference: GeminaTimeoutException's constructor
     * has no previous-exception slot, so the failure that ran past the
     * deadline is not chained (getPrevious() is null).
     */
    public function testKnownDifferenceAFailedPollThatEndsAfterTheDeadlineIsTheTimeoutWithNoPrevious(): void
    {
        $documents = $this->mockDocuments();
        $polls = 0;
        $documents->expects(self::exactly(3))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnCallback(static function () use (&$polls): DocumentProcessingResultOutDTO {
                if (++$polls === 3) {
                    usleep(400_000);
                }
                throw new ApiException("[503] blip {$polls}", 503, [], 'upstream connect error');
            });
        $client = $this->client($documents);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID, ['timeoutSeconds' => 0.3, 'initialIntervalSeconds' => 0.01]);
            self::fail('Expected GeminaTimeoutException');
        } catch (GeminaTimeoutException $e) {
            self::assertSame(self::CORRELATION_ID, $e->getCorrelationId());
            self::assertNull($e->getPrevious());
        }
    }

    /** Guard (R2): the first wait honours maxIntervalSeconds too. */
    public function testGuardTheFirstWaitIsCappedByTheMaxInterval(): void
    {
        $documents = $this->mockDocuments();
        $documents->method('getDocumentProcessingResultByCorrelationId')
            ->willReturn($this->processingResult('success'));
        $client = $this->client($documents);

        $client->waitForProcessingResult(self::CORRELATION_ID, ['initialIntervalSeconds' => 60.0, 'maxIntervalSeconds' => 5.0]);

        self::assertEqualsWithDelta([5.0], $this->sleeps, 1e-9);
    }

    // ------------------------------------------------------------------
    // The poll reads a failed body as the processing error only with a meta
    // object (contract §2 step 4a); the API's auth and rate-limit envelopes
    // (meta null) are transient
    // ------------------------------------------------------------------

    /** @return array<string, array{int}> */
    public static function envelopeStatusesWhilePolling(): array
    {
        return ['401' => [401], '429' => [429]];
    }

    #[DataProvider('envelopeStatusesWhilePolling')]
    public function testAnEnvelopeWithMetaNullWhilePollingIsRetriedAndTheThirdRethrown(int $status): void
    {
        $body = self::failedEnvelope($status === 401 ? 'AUTHENTICATION_ERROR' : 'RATE_LIMIT_ERROR', 'try again', null);
        $errors = [
            new ApiException("[{$status}] one", $status, [], $body),
            new ApiException("[{$status}] two", $status, [], $body),
            new ApiException("[{$status}] three", $status, [], $body),
        ];

        foreach (['processDocument', 'waitForProcessingResult'] as $helper) {
            $documents = $this->mockDocuments();
            $documents->method('createWebDocumentProcessingRequest')
                ->willReturn($this->processingResult('pending'));
            $polls = 0;
            $documents->expects(self::exactly(3))
                ->method('getDocumentProcessingResultByCorrelationId')
                ->willReturnCallback(static function () use (&$polls, $errors): DocumentProcessingResultOutDTO {
                    throw $errors[$polls++];
                });
            $client = $this->client($documents);

            try {
                $helper === 'processDocument'
                    ? $client->processDocument($this->urlSource(), ['invoice_headers'])
                    : $client->waitForProcessingResult(self::CORRELATION_ID);
                self::fail("{$helper}: expected ApiException");
            } catch (ApiException $e) {
                self::assertSame($errors[2], $e, $helper);
            }
        }
    }

    /** A failed body the result model can't read keeps the native error, a transient failure. */
    public function testAFailedPollBodyTheResultModelCantReadIsRetried(): void
    {
        $body = '{"status":"failed","errors":[{"error_code":"INTERNAL_ERROR"}],"meta":{"correlationId":"corr-123"},"data":null,"servedAt":"not-a-date"}';
        $documents = $this->mockDocuments();
        $documents->expects(self::exactly(2))
            ->method('getDocumentProcessingResultByCorrelationId')
            ->willReturnOnConsecutiveCalls(
                self::throwException(new ApiException('[500] Server error', 500, [], $body)),
                $this->processingResult('success'),
            );
        $client = $this->client($documents);

        self::assertSame('success', (string) $client->waitForProcessingResult(self::CORRELATION_ID)->getStatus());
    }

    /** Contract §4 #12: a 401 envelope on processDocument's submit is the processing error. */
    #[DataProvider('submitRoutes')]
    public function testProcessDocumentSubmit401EnvelopeRaisesTheProcessingError(bool $url): void
    {
        $body = self::failedEnvelope('AUTHENTICATION_ERROR', 'invalid API key', null);
        $client = $this->client($url ? null : $this->mockDocuments(), submitResponses: [self::json(401, $body)]);

        try {
            $client->processDocument($url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected GeminaProcessingException');
        } catch (GeminaProcessingException $e) {
            self::assertSame([401, $body], [$e->getHttpStatus(), $e->getResponseBody()]);
            self::assertSame('AUTHENTICATION_ERROR', $e->getResult()->getErrors()[0]['error_code']);
            self::assertInstanceOf(ApiException::class, $e->getPrevious());
        }
        self::assertCount(1, $this->httpHistory);
        self::assertSame([], $this->sleeps);
    }

    /** Contract §4 #11: three readiness-query failures in a row rethrow the last, unchanged. */
    public function testWaitForIndexingReadyRethrowsTheThirdQueryFailureInARow(): void
    {
        $client = $this->client(null, submitResponses: [
            new Response(503, ['Content-Type' => 'text/plain'], 'upstream connect error'),
            new Response(502, ['Content-Type' => 'text/plain'], 'bad gateway'),
            new Response(503, ['Content-Type' => 'text/plain'], 'the third'),
            self::queryReply('ready'),
        ]);

        try {
            $client->waitForIndexingReady('inv-42', 'user-7');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(503, $e->getCode());
            self::assertSame('the third', $e->getResponseBody());
        }
        self::assertCount(3, $this->httpHistory);
    }

    // ------------------------------------------------------------------
    // One terminal set: success, partial, empty, failed. Any other status
    // keeps polling (R4)
    // ------------------------------------------------------------------

    public function testAnUnknownStatusWhilePollingKeepsPolling(): void
    {
        $unknown = json_encode(['status' => 'queued_for_review', 'meta' => ['correlationId' => self::CORRELATION_ID]], JSON_THROW_ON_ERROR);
        $client = $this->client(null, submitResponses: [self::json(200, $unknown), self::json(200, $this->resultJson('success'))]);

        $result = $client->waitForProcessingResult(self::CORRELATION_ID);

        self::assertSame('success', (string) $result->getStatus());
        self::assertCount(2, $this->httpHistory);
    }

    public function testProcessDocumentPollsAnUnknownSubmitStatusThatHasACorrelationId(): void
    {
        $unknown = json_encode(['status' => 'queued_for_review', 'data' => null, 'meta' => self::ACCEPTED_META], JSON_THROW_ON_ERROR);
        $client = $this->client(null, submitResponses: [
            self::json(202, $unknown),
            self::json(200, $this->resultJson('success', self::ACCEPTED_CORRELATION_ID)),
        ]);

        $result = $client->processDocument($this->tempInvoicePath(), ['invoice_headers']);

        self::assertSame('success', (string) $result->getStatus());
        self::assertCount(2, $this->httpHistory);
        self::assertSame(
            'https://api.example.invalid/api/v1/documents/results/' . self::ACCEPTED_CORRELATION_ID,
            (string) $this->httpHistory[1]['request']->getUri(),
        );
    }

    public function testProcessDocumentUnknownSubmitStatusWithoutACorrelationIdIsMalformed(): void
    {
        $client = $this->client(null, submitResponses: [self::json(202, '{"status":"queued_for_review","data":null,"meta":{}}')]);

        try {
            $client->processDocument($this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected GeminaException');
        } catch (GeminaException $e) {
            self::assertSame(GeminaException::class, get_class($e));
            self::assertStringContainsString('correlationId', $e->getMessage());
        }
        self::assertCount(1, $this->httpHistory);
    }

    // ------------------------------------------------------------------
    // A failed envelope the result model can't read is the malformed-response
    // error, with its status and body (R6)
    // ------------------------------------------------------------------

    /** @return array<string, array{string, bool}> */
    public static function unreadableFailedEnvelopes(): array
    {
        $badDate = '{"status":"failed","errors":[{"error_code":"CONFLICT_ERROR"}],"meta":null,"data":null,"servedAt":"not-a-date"}';
        $badData = '{"status":"failed","errors":[{}],"meta":null,"data":{"extractions":1}}';

        return [
            'invalid servedAt, file' => [$badDate, false],
            'invalid servedAt, url' => [$badDate, true],
            'data the model refuses, file' => [$badData, false],
            'data the model refuses, url' => [$badData, true],
        ];
    }

    #[DataProvider('unreadableFailedEnvelopes')]
    public function testSubmitDocumentFailedEnvelopeTheModelCantReadIsMalformed(string $body, bool $url): void
    {
        $error = self::assertMalformed($this->submitAgainst(self::json(409, $body), $url), 409, $body);

        self::assertInstanceOf(\InvalidArgumentException::class, $error->getPrevious());
        self::assertUnreadableDateIsChained($body, $error);
    }

    /** An unreadable date-time: the model's InvalidArgumentException chains DateTime's own error. */
    private static function assertUnreadableDateIsChained(string $body, GeminaException $error): void
    {
        if (str_contains($body, 'not-a-date')) {
            self::assertInstanceOf(\Exception::class, $error->getPrevious()?->getPrevious());
        }
    }

    #[DataProvider('unreadableFailedEnvelopes')]
    public function testProcessDocumentFailedEnvelopeTheModelCantReadIsMalformed(string $body, bool $url): void
    {
        $client = $this->client($url ? null : $this->mockDocuments(), submitResponses: [self::json(409, $body)]);

        try {
            $client->processDocument($url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected GeminaException');
        } catch (GeminaException $e) {
            $error = self::assertMalformed($e, 409, $body);
            self::assertInstanceOf(\InvalidArgumentException::class, $error->getPrevious());
            self::assertUnreadableDateIsChained($body, $error);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function unreadable2xxSubmitBodies(): array
    {
        $html = '<html>gateway</html>';
        $badData = '{"status":"in_process","errors":[],"meta":{"correlationId":"' . self::ACCEPTED_CORRELATION_ID . '"},"data":{"extractions":1}}';

        return [
            'not JSON, file' => [$html, false],
            'not JSON, url' => [$html, true],
            'data the model refuses, file' => [$badData, false],
            'data the model refuses, url' => [$badData, true],
        ];
    }

    /** A 2xx submit body processDocument can't read is the malformed-response error, with its response. */
    #[DataProvider('unreadable2xxSubmitBodies')]
    public function testProcessDocument2xxSubmitBodyItCantReadIsMalformed(string $body, bool $url): void
    {
        $client = $this->client(null, submitResponses: [self::json(202, $body)]);

        try {
            $client->processDocument($url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected GeminaException');
        } catch (GeminaException $e) {
            self::assertMalformed($e, 202, $body);
        }
        self::assertCount(1, $this->httpHistory);
        self::assertSame([], $this->sleeps);
    }

    /**
     * processDocument's submit follows submitDocument's rules (contract §2,
     * rules 1-4): a 200 failed body whose errors are not a list of objects is
     * malformed, not the processing error.
     */
    #[DataProvider('submitRoutes')]
    public function testProcessDocument200FailedWithStringErrorsIsMalformed(bool $url): void
    {
        $body = '{"status":"failed","data":null,"meta":{},"errors":["upstream unavailable"]}';
        $client = $this->client(null, submitResponses: [self::json(200, $body)]);

        try {
            $client->processDocument($url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected GeminaException');
        } catch (GeminaException $e) {
            self::assertMalformed($e, 200, $body);
        }
        self::assertCount(1, $this->httpHistory);
    }

    /** A 200 failed envelope is the processing error with its response, as in submitDocument. */
    #[DataProvider('submitRoutes')]
    public function testProcessDocument200FailedEnvelopeRaisesTheProcessingErrorWithItsResponse(bool $url): void
    {
        $body = self::failedEnvelope('PROCESSING_ERROR', 'unreadable document');
        $client = $this->client(null, submitResponses: [self::json(200, $body)]);

        try {
            $client->processDocument($url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected GeminaProcessingException');
        } catch (GeminaProcessingException $e) {
            self::assertSame([200, $body], [$e->getHttpStatus(), $e->getResponseBody()]);
            self::assertSame('PROCESSING_ERROR', $e->getResult()->getErrors()[0]['error_code']);
        }
        self::assertCount(1, $this->httpHistory);
        self::assertSame([], $this->sleeps);
    }

    // ------------------------------------------------------------------
    // An injected Guzzle client with http_errors off (Astra 5)
    // ------------------------------------------------------------------

    /**
     * Regression: the generated query returned the 429's FoundationDTO, read
     * as an unexpected type on the first attempt: the 429, its headers and
     * the two retries were lost.
     */
    public function testWaitForIndexingReadyRetriesA429FromAClientWithHttpErrorsOffThenRethrowsIt(): void
    {
        $body = self::failedEnvelope('RATE_LIMIT_ERROR', 'too many queries', null);
        $reply = static fn (): Response => new Response(429, ['Content-Type' => 'application/json', 'Retry-After' => '7'], $body);
        $client = $this->client(null, submitResponses: [$reply(), $reply(), $reply()], clientConfig: ['http_errors' => false]);

        try {
            $client->waitForIndexingReady('inv-42', 'user-7');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(429, $e->getCode());
            self::assertSame(['7'], $e->getResponseHeaders()['Retry-After'] ?? null);
            self::assertSame($body, $e->getResponseBody());
            self::assertInstanceOf(\Gemina\Sdk\Model\FoundationDTO::class, $e->getResponseObject());
        }
        self::assertCount(3, $this->httpHistory);
    }

    /**
     * Regression: processDocument's URL submit ran the generated typed call,
     * which returns a 422's HTTPValidationError when http_errors is off, read
     * as an unexpected type: the 422 and its body were lost.
     */
    public function testProcessDocumentUrl422FromAClientWithHttpErrorsOffKeepsTheTypedApiException(): void
    {
        $body = '{"detail":[{"loc":["body","url"],"msg":"bad","type":"value_error"}]}';
        $client = $this->client(null, submitResponses: [self::json(422, $body)], clientConfig: ['http_errors' => false]);

        try {
            $client->processDocument(new UrlSource(self::SAMPLE_URL), ['invoice_headers']);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame([422, $body], [$e->getCode(), $e->getResponseBody()]);
            self::assertSame(['application/json'], $e->getResponseHeaders()['Content-Type'] ?? null);
            self::assertInstanceOf(HTTPValidationError::class, $e->getResponseObject());
        }
        self::assertCount(1, $this->httpHistory);
    }

    /**
     * Regression: the generated poll returned a 404's FoundationDTO when
     * http_errors is off, read as an unexpected type on the first poll.
     */
    public function testAPoll404FromAClientWithHttpErrorsOffIsRetriedThenRethrown(): void
    {
        $body = self::failedEnvelope('NOT_FOUND_ERROR', 'no such request', null);
        $reply = static fn (): Response => self::json(404, $body);
        $client = $this->client(null, submitResponses: [$reply(), $reply(), $reply()], clientConfig: ['http_errors' => false]);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame([404, $body], [$e->getCode(), $e->getResponseBody()]);
            self::assertInstanceOf(\Gemina\Sdk\Model\FoundationDTO::class, $e->getResponseObject());
        }
        self::assertCount(3, $this->httpHistory);
    }

    // ------------------------------------------------------------------
    // The lookup failure (round 2, S1): the poll's 404 for a correlation
    // that is missing or not the caller's is the native HTTP error, at once
    // ------------------------------------------------------------------

    /** The API's 404 for an unknown correlation, as production sends it (no detail). */
    private const LOOKUP_404_BODY = '{"status":"failed","meta":{"externalId":null,"correlationId":"' . self::CORRELATION_ID
        . '","userId":null},"data":null,"errors":[{"error_code":"CORRELATION_NOT_FOUND_ERROR",'
        . '"description":"Unable to locate the requested correlation."}],'
        . '"servedAt":"2026-12-02T10:00:00.000000","servedAtTimestamp":1796205600.0}';

    /** The lookup 404 itself: the ApiException the poll built, not the processing error. */
    private static function assertLookup404(\Throwable $outcome): void
    {
        self::assertSame(ApiException::class, get_class($outcome));
        self::assertSame([404, self::LOOKUP_404_BODY], [$outcome->getCode(), $outcome->getResponseBody()]);
    }

    public function testWaitForProcessingResultRaisesTheLookup404AtOnce(): void
    {
        $client = $this->client(null, submitResponses: [
            self::json(404, self::LOOKUP_404_BODY),
            self::json(200, $this->resultJson('success')),
        ]);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID);
            self::fail('Expected ApiException');
        } catch (\Throwable $e) {
            self::assertLookup404($e);
        }
        self::assertCount(1, $this->httpHistory, 'one poll; the queued success is never fetched');
    }

    public function testProcessDocumentRaisesTheLookup404OnItsFirstPollAtOnce(): void
    {
        $client = $this->client(null, submitResponses: [
            self::json(202, self::ACCEPTED_BODY),
            self::json(404, self::LOOKUP_404_BODY),
            self::json(200, $this->resultJson('success')),
        ]);

        try {
            $client->processDocument(new UrlSource(self::SAMPLE_URL), ['invoice_headers']);
            self::fail('Expected ApiException');
        } catch (\Throwable $e) {
            self::assertLookup404($e);
        }
        self::assertCount(2, $this->httpHistory, 'the submit and one poll');
    }

    /** It is the lookup error even when it arrives after the deadline, not the timeout. */
    public function testTheLookup404ThatEndsAfterTheDeadlineIsStillTheLookup404(): void
    {
        $client = $this->client(null, submitResponses: [
            static function (): Response {
                usleep(400_000);

                return self::json(404, self::LOOKUP_404_BODY);
            },
        ]);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID, ['timeoutSeconds' => 0.3, 'initialIntervalSeconds' => 0.01]);
            self::fail('Expected ApiException');
        } catch (\Throwable $e) {
            self::assertLookup404($e);
        }
    }

    // ------------------------------------------------------------------
    // The credential rejection (round 3, #1): the poll's 403 for a rejected
    // API key is the native HTTP error, at once, like the lookup 404. Its
    // meta is an object with null fields, so the failed-result reading alone
    // took it for the processing error.
    // ------------------------------------------------------------------

    /** The API's 403 for a revoked or unknown key, as production sends it (no detail). */
    private const REVOKED_KEY_403_BODY = '{"servedAt":"2026-12-02T10:00:00.000000","servedAtTimestamp":1796205600.0,'
        . '"createdAt":null,"createdAtTimestamp":null,"status":"failed",'
        . '"meta":{"externalId":null,"correlationId":null,"userId":null},"data":null,'
        . '"errors":[{"error_code":"ACCESS_DENIED_ERROR","description":"Access Denied: API Key has been revoked or expired.'
        . ' Create a key at https://console.gemina.co/api-keys"}]}';

    /** The API's 403 for a source IP outside the key's allowlist: the same envelope, another code. */
    private const IP_NOT_ALLOWED_403_BODY = '{"servedAt":"2026-12-02T10:00:00.000000","servedAtTimestamp":1796205600.0,'
        . '"createdAt":null,"createdAtTimestamp":null,"status":"failed",'
        . '"meta":{"externalId":null,"correlationId":null,"userId":null},"data":null,'
        . '"errors":[{"error_code":"IP_NOT_ALLOWED","description":"IP Not Allowed: Access Denied: source IP not in this API'
        . ' key\'s IP allowlist. Add the IP to the allowlist or disable it. Manage keys at https://console.gemina.co/api-keys"}]}';

    /** @return array<string, array{string}> */
    public static function credentialRejections(): array
    {
        return ['revoked key' => [self::REVOKED_KEY_403_BODY], 'IP not allowed' => [self::IP_NOT_ALLOWED_403_BODY]];
    }

    /** The credential rejection itself: the ApiException the poll built, not the processing error. */
    private static function assertCredentialRejection(\Throwable $outcome, string $body): void
    {
        self::assertSame(ApiException::class, get_class($outcome), $outcome->getMessage());
        self::assertSame([403, $body], [$outcome->getCode(), $outcome->getResponseBody()]);
    }

    #[DataProvider('credentialRejections')]
    public function testWaitForProcessingResultRaisesTheCredentialRejection403AtOnce(string $body): void
    {
        $client = $this->client(null, submitResponses: [
            self::json(403, $body),
            self::json(200, $this->resultJson('success')),
        ]);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID);
            self::fail('Expected ApiException');
        } catch (\Throwable $e) {
            self::assertCredentialRejection($e, $body);
        }
        self::assertCount(1, $this->httpHistory, 'one poll; the queued success is never fetched');
    }

    #[DataProvider('credentialRejections')]
    public function testProcessDocumentRaisesTheCredentialRejection403OnItsFirstPollAtOnce(string $body): void
    {
        $client = $this->client(null, submitResponses: [
            self::json(202, self::ACCEPTED_BODY),
            self::json(403, $body),
            self::json(200, $this->resultJson('success')),
        ]);

        try {
            $client->processDocument(new UrlSource(self::SAMPLE_URL), ['invoice_headers']);
            self::fail('Expected ApiException');
        } catch (\Throwable $e) {
            self::assertCredentialRejection($e, $body);
        }
        self::assertCount(2, $this->httpHistory, 'the submit and one poll');
    }

    /** Guard: a failed result served as 403 under another code is still the processing error. */
    public function testGuardAFailedResultServedAs403UnderAnotherCodeIsTheProcessingError(): void
    {
        $client = $this->client(null, submitResponses: [
            self::json(403, self::failedEnvelope('EXTRACTION_ERROR', 'could not read the document')),
            self::json(200, $this->resultJson('success')),
        ]);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID);
            self::fail('Expected GeminaProcessingException');
        } catch (GeminaProcessingException $e) {
            self::assertSame(self::ACCEPTED_CORRELATION_ID, $e->getResult()->getMeta()?->getCorrelationId());
        }
        self::assertCount(1, $this->httpHistory);
    }

    /** Guard: a 403 without the envelope (a proxy's page) stays transient: the third is rethrown. */
    public function testGuardA403WithoutTheEnvelopeIsRetriedAndTheThirdRethrown(): void
    {
        $page = static fn (int $n): Response => new Response(403, ['Content-Type' => 'text/html'], "<html>Forbidden {$n}</html>");
        $client = $this->client(null, submitResponses: [$page(1), $page(2), $page(3), self::json(200, $this->resultJson('success'))]);

        try {
            $client->waitForProcessingResult(self::CORRELATION_ID);
            self::fail('Expected ApiException');
        } catch (\Throwable $e) {
            self::assertSame(ApiException::class, get_class($e), $e->getMessage());
            self::assertSame([403, '<html>Forbidden 3</html>'], [$e->getCode(), $e->getResponseBody()]);
        }
        self::assertCount(3, $this->httpHistory);
    }

    // ------------------------------------------------------------------
    // A readiness query answered 200 with no meta (round 2, S2)
    // ------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function readinessBodiesWithoutMeta(): array
    {
        return ['no meta key' => ['{"items":[]}'], 'JSON null' => ['null']];
    }

    #[DataProvider('readinessBodiesWithoutMeta')]
    public function testAReadinessQueryAnswered200WithoutMetaIsMalformedAfterOneQuery(string $body): void
    {
        $client = $this->client(null, submitResponses: [self::json(200, $body), self::queryReply('ready')]);

        try {
            $client->waitForIndexingReady('inv-42', 'user-7');
            self::fail('Expected GeminaException');
        } catch (\Throwable $e) {
            self::assertSame(GeminaException::class, get_class($e));
            self::assertSame('Malformed server response: the retrieval query response has no meta.', $e->getMessage());
        }
        self::assertCount(1, $this->httpHistory);
    }

    /** The facade's own poll is bounded by the budget left, as the readiness query is. */
    public function testThePollIsBoundedByTheBudgetLeft(): void
    {
        $client = $this->client(null, submitResponses: [self::json(200, $this->resultJson('success'))]);

        $client->waitForProcessingResult(self::CORRELATION_ID, ['timeoutSeconds' => 10.0]);

        self::assertSame(
            'https://api.example.invalid/api/v1/documents/results/' . self::CORRELATION_ID,
            (string) $this->httpHistory[0]['request']->getUri(),
        );
        self::assertEqualsWithDelta(8.0, $this->httpHistory[0]['options']['timeout'] ?? null, 0.05);
    }

    /** Guard: submitDocument already reads the status first, whatever the client's http_errors. */
    #[DataProvider('submitRoutes')]
    public function testGuardSubmitDocument422FromAClientWithHttpErrorsOffKeepsTheTypedApiException(bool $url): void
    {
        $body = '{"detail":[{"loc":["body","url"],"msg":"bad","type":"value_error"}]}';
        $client = $this->client(null, submitResponses: [self::json(422, $body)], clientConfig: ['http_errors' => false]);

        try {
            $client->submitDocument($url ? new UrlSource(self::SAMPLE_URL) : $this->tempInvoicePath(), ['invoice_headers']);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame([422, $body], [$e->getCode(), $e->getResponseBody()]);
            self::assertInstanceOf(HTTPValidationError::class, $e->getResponseObject());
        }
    }

    // ------------------------------------------------------------------
    // Resuming with a saved correlation id (R7, R8)
    // ------------------------------------------------------------------

    public function testTheTimeoutErrorSaysToResumeWithWaitForProcessingResult(): void
    {
        $error = new GeminaTimeoutException(self::CORRELATION_ID);

        self::assertStringContainsString('waitForProcessingResult', $error->getMessage());
        self::assertStringContainsString(self::CORRELATION_ID, $error->getMessage());
    }

    public function testWaitForProcessingResultRejectsAnEmptyCorrelationIdBeforeAnyRequest(): void
    {
        $client = $this->client(null);

        try {
            $client->waitForProcessingResult('');
            self::fail('Expected GeminaException');
        } catch (GeminaException $e) {
            self::assertSame(GeminaException::class, get_class($e));
            self::assertStringContainsString('correlationId', $e->getMessage());
        }
        self::assertSame([], $this->httpHistory);
        self::assertSame([], $this->sleeps);
    }

    /**
     * @param array<string, mixed> $value
     * @return array<string, mixed> $value with its keys sorted, recursively
     */
    private function sortedKeys(array $value): array
    {
        ksort($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortedKeys($item);
            }
        }

        return $value;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function mockDocuments(): DocumentApi&MockObject
    {
        return $this->createMock(DocumentApi::class);
    }

    /**
     * @param DocumentApi|null $documents a mocked generated API, or null to run
     *        the real generated DocumentApi over the same mocked HTTP stack
     * @param list<Response|callable> $submitResponses queued HTTP responses for the
     *        hand-rolled multipart submit (and, with $documents null, for the
     *        generated API's requests too)
     * @param array<string, mixed> $clientConfig further Guzzle client options
     */
    private function client(
        ?DocumentApi $documents,
        float $randomValue = 0.5,
        array $submitResponses = [],
        array $clientConfig = [],
    ): GeminaClient {
        $this->sleeps = [];
        $this->httpHistory = [];

        $handlerStack = HandlerStack::create(new MockHandler($submitResponses));
        $handlerStack->push(Middleware::history($this->httpHistory));

        return new GeminaClient('test-api-key', 'https://api.example.invalid', [
            'httpClient' => new Client(['handler' => $handlerStack] + $clientConfig),
            'apis' => $documents !== null ? ['documents' => $documents] : [],
            'sleeper' => function (float $seconds): void {
                $this->sleeps[] = $seconds;
            },
            'random' => static fn (): float => $randomValue,
        ]);
    }

    /** A client on $mock with the real generated APIs and Guzzle's default middleware. */
    private function rawClient(MockHandler $mock): GeminaClient
    {
        return new GeminaClient('test-api-key', 'https://api.example.invalid', [
            'httpClient' => new Client(['handler' => HandlerStack::create($mock)]),
        ]);
    }

    private function processingResult(string $status, ?string $correlationId = self::CORRELATION_ID): DocumentProcessingResultOutDTO
    {
        $data = ['status' => $status];
        if ($correlationId !== null) {
            $data['meta'] = new DocumentProcessingMetaOutDTO(['correlation_id' => $correlationId]);
        }

        return new DocumentProcessingResultOutDTO($data);
    }

    private function resultJson(string $status, ?string $correlationId = self::CORRELATION_ID): string
    {
        return json_encode([
            'status' => $status,
            'meta' => ['correlationId' => $correlationId],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The JSON body of the single request the URL submit sent.
     *
     * @return array<string, mixed>
     */
    private function urlSubmitBody(): array
    {
        self::assertCount(1, $this->httpHistory);
        $request = $this->httpHistory[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.example.invalid/api/v1/documents/requests/web', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));

        return json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function urlSource(): UrlSource
    {
        return new UrlSource('https://example.com/invoice.pdf');
    }

    private function tempInvoicePath(): string
    {
        if ($this->tempFile === '') {
            $this->tempFile = sys_get_temp_dir() . '/gemina-sdk-test-' . bin2hex(random_bytes(6)) . '.png';
            file_put_contents($this->tempFile, 'fake-image-bytes');
        }

        return $this->tempFile;
    }
}
