<?php

declare(strict_types=1);

namespace Gemina\Sdk\Tests;

use Gemina\Sdk\Api\TemplatesApi;
use Gemina\Sdk\GeminaClient;
use Gemina\Sdk\Model\GenerateTemplateFromUrlInDTO;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The file part of every upload, as captured on the wire: its name, its
 * Content-Type and its bytes.
 *
 * CI also runs this file alone on guzzlehttp/psr7 1.x (tools/php_psr7_v1),
 * whose MimeType table lacks .heic, .heif and .avif, so it depends only on
 * the SDK and the MultipartParts trait.
 *
 * "Defect" tests failed on 0.17.2; "guard" tests pin behaviour that already
 * worked.
 */
final class MultipartWireTest extends TestCase
{
    use MultipartParts;

    private const TARGET_BYTES = "target-bytes\x00\xff";

    /** A terminal submit response, so processDocument returns without polling. */
    private const TERMINAL_RESULT = '{"status":"success","meta":{"correlationId":"corr-1"}}';

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $httpHistory = [];

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/gemina-sdk-wire-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir . '/blob123', self::TARGET_BYTES);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->dir . '/' . $entry);
            }
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * Every generated operation with a file part, called through the facade.
     *
     * @return array<string, array{callable(GeminaClient, mixed): mixed, int}>
     */
    public static function generatedUploads(): array
    {
        return [
            'fileTag()->tagDocument' => [
                static fn (GeminaClient $client, $file) => $client->fileTag()->tagDocument($file),
                200,
            ],
            'fileTag()->tagDocumentByUser' => [
                static fn (GeminaClient $client, $file) => $client->fileTag()->tagDocumentByUser($file),
                200,
            ],
            'documents()->resumeTutorialRequest' => [
                static fn (GeminaClient $client, $file) => $client->documents()->resumeTutorialRequest('attempt-1', $file),
                202,
            ],
            'templates()->generateTemplate' => [
                static fn (GeminaClient $client, $file) => $client->templates()->generateTemplate($file),
                201,
            ],
            'templates()->generateTemplateQueued' => [
                static fn (GeminaClient $client, $file) => $client->templates()->generateTemplateQueued($file),
                202,
            ],
        ];
    }

    /**
     * Defect: the generated writer named the part after the resolved file
     * ("blob123") and typed it from that name (application/octet-stream).
     * On PSR-7 1.x the type comes only from the SDK's table: 1.x has no
     * ".heic".
     */
    #[DataProvider('generatedUploads')]
    public function testSymlinkOnGeneratedUploadIsSentUnderTheLinkName(callable $upload, int $status): void
    {
        $file = $this->symlink('scan.heic');

        $client = $this->client($status, '{}');
        $upload($client, new \SplFileObject($file, 'rb'));

        $this->assertSingleFilePart('scan.heic', 'image/heic');
    }

    /**
     * Defect: Guzzle has no ".hif" (the extension Canon and Sony cameras use
     * for HEIC), so the helper's part went out as application/octet-stream.
     */
    public function testHifThroughProcessDocumentIsSentAsImageHeic(): void
    {
        $file = $this->dir . '/scan.hif';
        copy($this->dir . '/blob123', $file);

        $client = $this->client(200, self::TERMINAL_RESULT);
        $client->processDocument($file, ['invoice_headers']);

        $this->assertFilePart('scan.hif', 'image/heic');
    }

    /** @return array<string, array{string, string}> */
    public static function extensionsOnlyTheSdkTableTypes(): array
    {
        return [
            'heif' => ['scan.heif', 'image/heif'],
            'avif' => ['scan.avif', 'image/avif'],
        ];
    }

    /**
     * Guard: PSR-7 1.x has no type for ".heif" or ".avif", so on that job
     * only the SDK's table types these parts.
     */
    #[DataProvider('extensionsOnlyTheSdkTableTypes')]
    public function testHeifAndAvifAreTypedFromTheSdkTable(string $name, string $type): void
    {
        $file = $this->dir . '/' . $name;
        copy($this->dir . '/blob123', $file);

        $client = $this->client(200, self::TERMINAL_RESULT);
        $client->processDocument($file, ['invoice_headers']);

        $this->assertFilePart($name, $type);
    }

    /** New: submitDocument sends processDocument's file part, ".hif" as image/heic. */
    public function testHifThroughSubmitDocumentIsSentAsImageHeic(): void
    {
        $file = $this->dir . '/scan.hif';
        copy($this->dir . '/blob123', $file);

        $client = $this->client(200, self::TERMINAL_RESULT);
        $client->submitDocument($file, ['invoice_headers']);

        $this->assertFilePart('scan.hif', 'image/heic');
    }

    /**
     * The helper's file submit and a generated upload, each given a path.
     *
     * @return array<string, array{callable(GeminaClient, string): mixed, string}>
     */
    public static function uploadsByPath(): array
    {
        return [
            'processDocument' => [
                static fn (GeminaClient $client, string $path) => $client->processDocument($path, ['invoice_headers']),
                self::TERMINAL_RESULT,
            ],
            'fileTag()->tagDocument' => [
                static fn (GeminaClient $client, string $path) => $client->fileTag()->tagDocument(new \SplFileObject($path, 'rb')),
                '{}',
            ],
        ];
    }

    /**
     * Defect: before PHP 8.2, strtolower() follows LC_CTYPE, and under a
     * single-byte Turkish locale "HIF" lower-cases to "hıf" with a dotless
     * ı. The part type lookup then missed, and Guzzle has no type for .hif.
     */
    #[DataProvider('uploadsByPath')]
    public function testUppercaseHifIsHeicUnderASingleByteTurkishLocale(callable $upload, string $responseBody): void
    {
        $file = $this->symlink('SCAN.HIF');

        $previous = setlocale(LC_CTYPE, '0');
        if (setlocale(LC_CTYPE, 'tr_TR.ISO-8859-9', 'tr_TR.ISO8859-9') === false) {
            $this->markTestSkipped('the tr_TR.ISO-8859-9 locale is not installed here');
        }
        try {
            $upload($this->client(200, $responseBody), $file);
        } finally {
            setlocale(LC_CTYPE, $previous);
        }

        $this->assertFilePart('SCAN.HIF', 'image/heic');
    }

    /**
     * Defect: Guzzle reads the filename "0" as missing and falls back to the
     * stream's URI, the resolved path, so a link named "0" went out under its
     * target's name.
     */
    #[DataProvider('uploadsByPath')]
    public function testLinkNamedZeroIsSentAsZero(callable $upload, string $responseBody): void
    {
        $file = $this->symlink('0');

        $upload($this->client(200, $responseBody), $file);

        // The type is Guzzle's for a name with no extension, which differs
        // between PSR-7 majors.
        self::assertSame('0', $this->filePart()['filename']);
    }

    /**
     * Defect on the generated route (a link went out under its target's
     * name); a guard on processDocument, which already used the caller's
     * name. The name goes out as raw UTF-8, which the API decodes.
     *
     * Also a guard for the locale: basename() is documented as locale-aware,
     * and Guzzle calls it again on the name it writes. PHP 8 starts with
     * LC_CTYPE=C.UTF-8 whatever the environment says, so the test switches
     * to each non-UTF-8 locale this machine has ("C" always exists).
     */
    #[DataProvider('uploadsByPath')]
    public function testHebrewNameIsSentUnchangedUnderNonUtf8Locales(callable $upload, string $responseBody): void
    {
        $file = $this->symlink('חשבונית.png');

        $previous = setlocale(LC_CTYPE, '0');
        $ran = [];
        try {
            foreach (['C', 'en_US.ISO-8859-1', 'he_IL.ISO-8859-8'] as $locale) {
                if (setlocale(LC_CTYPE, $locale) === false) {
                    continue;
                }
                $ran[] = $locale;

                $upload($this->client(200, $responseBody), $file);

                $this->assertFilePart('חשבונית.png', 'image/png', $locale);
            }
        } finally {
            setlocale(LC_CTYPE, $previous);
        }
        self::assertContains('C', $ran);
    }

    /**
     * Guard: a raw fopen() resource is not an SplFileObject, so it keeps
     * Guzzle's handling: the name and type come from the stream's URI.
     */
    public function testGuardRawResourceOnGeneratedUploadKeepsGuzzlesNaming(): void
    {
        $file = $this->symlink('raw.pdf');

        $client = $this->client(200, '{}');
        $client->fileTag()->tagDocument(fopen($file, 'rb'));

        $this->assertSingleFilePart('raw.pdf', 'application/pdf');
    }

    /**
     * Defect: the generator named both generate_template and
     * generate_template_async's promise method generateTemplateAsync (and the
     * URL pair alike), so TemplatesApi failed to load.
     */
    public function testTemplatesApiLoadsWithTheQueuedMethodsRenamed(): void
    {
        $api = new TemplatesApi();

        foreach ([
            'generateTemplate', 'generateTemplateAsync',
            'generateTemplateQueued', 'generateTemplateQueuedAsync',
            'generateTemplateFromUrl', 'generateTemplateFromUrlAsync',
            'generateTemplateFromUrlQueued', 'generateTemplateFromUrlQueuedAsync',
        ] as $method) {
            self::assertTrue(method_exists($api, $method), $method);
        }

        // Each name reaches its own endpoint: swapping a pair in config/php.json
        // would leave every method present but queue the synchronous call.
        $file = new \SplFileObject($this->dir . '/blob123', 'rb');
        $url = new GenerateTemplateFromUrlInDTO(['url' => 'https://example.com/invoice.pdf']);
        foreach ([
            '/api/v1/templates/generate' => $api->generateTemplateRequest($file),
            '/api/v1/templates/generate/requests' => $api->generateTemplateQueuedRequest($file),
            '/api/v1/templates/generate/web' => $api->generateTemplateFromUrlRequest($url),
            '/api/v1/templates/generate/requests/web' => $api->generateTemplateFromUrlQueuedRequest($url),
        ] as $path => $request) {
            self::assertSame($path, $request->getUri()->getPath());
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function client(int $status, string $body): GeminaClient
    {
        $this->httpHistory = [];
        $handlerStack = HandlerStack::create(new MockHandler([
            new Response($status, ['Content-Type' => 'application/json'], $body),
        ]));
        $handlerStack->push(Middleware::history($this->httpHistory));

        return new GeminaClient('test-api-key', 'https://api.example.invalid', [
            'httpClient' => new Client(['handler' => $handlerStack]),
        ]);
    }

    /** A link named $name to the shared target file "blob123". */
    private function symlink(string $name): string
    {
        $link = $this->dir . '/' . $name;
        self::assertTrue(symlink($this->dir . '/blob123', $link));

        return $link;
    }

    /** The request's only part is the file part, with this name and type. */
    private function assertSingleFilePart(string $filename, string $contentType): void
    {
        self::assertSame(['file'], array_column($this->sentParts(), 'name'));
        $this->assertFilePart($filename, $contentType);
    }

    /** The one request sent has one file part with this name and type. */
    private function assertFilePart(string $filename, string $contentType, string $context = ''): void
    {
        $part = $this->filePart($context);
        self::assertSame($filename, $part['filename'], $context);
        self::assertSame($contentType, $part['contentType'], $context);
    }

    /**
     * The file part of the one request sent, which carries the target's bytes.
     *
     * @return array{name: string, filename: ?string, contentType: ?string, value: string}
     */
    private function filePart(string $context = ''): array
    {
        $files = array_values(array_filter($this->sentParts($context), static fn (array $part): bool => $part['name'] === 'file'));
        self::assertCount(1, $files, $context);
        self::assertSame(self::TARGET_BYTES, $files[0]['value'], $context);

        return $files[0];
    }

    /** @return list<array{name: string, filename: ?string, contentType: ?string, value: string}> */
    private function sentParts(string $context = ''): array
    {
        self::assertCount(1, $this->httpHistory, $context);

        return $this->multipartParts($this->httpHistory[0]['request']);
    }
}
