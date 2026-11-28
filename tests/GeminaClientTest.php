<?php

declare(strict_types=1);

namespace Gemina\Sdk\Tests;

use Gemina\Sdk\Api\DocumentApi;
use Gemina\Sdk\Api\WebhooksApi;
use Gemina\Sdk\ApiException;
use Gemina\Sdk\GeminaClient;
use Gemina\Sdk\GeminaException;
use Gemina\Sdk\GeminaProcessingException;
use Gemina\Sdk\GeminaTimeoutException;
use Gemina\Sdk\Model\DocumentProcessingMetaOutDTO;
use Gemina\Sdk\Model\DocumentProcessingResultOutDTO;
use Gemina\Sdk\Model\WebDocumentUploadInDTO;
use Gemina\Sdk\SdkVersion;
use Gemina\Sdk\UrlSource;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class GeminaClientTest extends TestCase
{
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

        // jitter = 1.0 → 2.0 + 3.0 + 4.5 + 6.75 = 16.25 elapsed >= 10 after the 4th wait
        self::assertEqualsWithDelta([2.0, 3.0, 4.5, 6.75], $this->sleeps, 1e-9);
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

    public function testNonTerminalSubmitWithoutCorrelationIdThrowsGeminaException(): void
    {
        $documents = $this->mockDocuments();
        $documents->method('createWebDocumentProcessingRequest')
            ->willReturn($this->processingResult('pending', correlationId: null));

        $client = $this->client($documents);

        $this->expectException(GeminaException::class);
        $this->expectExceptionMessage('correlationId');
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
    // Helpers
    // ------------------------------------------------------------------

    private function mockDocuments(): DocumentApi&MockObject
    {
        return $this->createMock(DocumentApi::class);
    }

    /**
     * @param DocumentApi|null $documents a mocked generated API, or null to run
     *        the real generated DocumentApi over the same mocked HTTP stack
     * @param list<Response> $submitResponses queued HTTP responses for the
     *        hand-rolled multipart submit (and, with $documents null, for the
     *        generated API's requests too)
     */
    private function client(
        ?DocumentApi $documents,
        float $randomValue = 0.5,
        array $submitResponses = [],
    ): GeminaClient {
        $this->sleeps = [];
        $this->httpHistory = [];

        $handlerStack = HandlerStack::create(new MockHandler($submitResponses));
        $handlerStack->push(Middleware::history($this->httpHistory));

        return new GeminaClient('test-api-key', 'https://api.example.invalid', [
            'httpClient' => new Client(['handler' => $handlerStack]),
            'apis' => $documents !== null ? ['documents' => $documents] : [],
            'sleeper' => function (float $seconds): void {
                $this->sleeps[] = $seconds;
            },
            'random' => static fn (): float => $randomValue,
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
     * Splits a multipart/form-data request into its parts by the boundary it
     * declared, keeping each part's name, filename, Content-Type and value
     * exactly as sent.
     *
     * @return list<array{name: string, filename: ?string, contentType: ?string, value: string}>
     */
    private function multipartParts(RequestInterface $request): array
    {
        self::assertSame(1, preg_match('/^multipart\/form-data; boundary=(\S+)$/', $request->getHeaderLine('Content-Type'), $m));
        $sections = explode('--' . $m[1], (string) $request->getBody());
        self::assertGreaterThan(2, count($sections));
        self::assertSame("--\r\n", array_pop($sections), 'multipart body is not closed by its boundary');
        self::assertSame('', array_shift($sections), 'unexpected multipart preamble');

        $parts = [];
        foreach ($sections as $section) {
            self::assertStringStartsWith("\r\n", $section);
            self::assertStringEndsWith("\r\n", $section);
            [$head, $value] = explode("\r\n\r\n", substr($section, 2, -2), 2) + [1 => null];
            self::assertNotNull($value, "malformed multipart part:\n" . $section);

            $headers = [];
            foreach (explode("\r\n", $head) as $line) {
                [$headerName, $headerValue] = array_map('trim', explode(':', $line, 2)) + [1 => null];
                self::assertNotNull($headerValue, 'malformed multipart part header: ' . $line);
                $headers[strtolower($headerName)] = $headerValue;
            }
            $disposition = $headers['content-disposition'] ?? '';
            self::assertSame(1, preg_match('/^form-data; name="([^"]*)"/', $disposition, $name), 'part without a name: ' . $disposition);

            $parts[] = [
                'name' => $name[1],
                'filename' => preg_match('/; filename="([^"]*)"/', $disposition, $filename) === 1 ? $filename[1] : null,
                'contentType' => $headers['content-type'] ?? null,
                'value' => $value,
            ];
        }

        return $parts;
    }

    /**
     * @param list<array{name: string, value: string}> $parts
     * @return list<string> the values of every part with that name, in wire order
     */
    private function partValues(array $parts, string $name): array
    {
        return array_values(array_map(
            static fn (array $part): string => $part['value'],
            array_filter($parts, static fn (array $part): bool => $part['name'] === $name),
        ));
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
