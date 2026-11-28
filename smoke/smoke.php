<?php

/**
 * Live smoke test: authenticated call against a real Gemina deployment.
 *
 * Usage:
 *   GEMINA_BASE_URL=https://api.staging.gemina.co GEMINA_API_KEY=... php smoke/smoke.php
 *
 * Opt-in, paid scenarios each UPLOAD a document and spend credits, so they
 * must never run against production by accident. Enable them explicitly
 * against a staging key that has credits (tools/smoke.py lists the flags):
 * GEMINA_SMOKE_TWO_TYPES, GEMINA_SMOKE_URL_UPLOAD.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Gemina\Sdk\GeminaClient;
use Gemina\Sdk\Model\DocumentProcessingResultOutDTO;
use Gemina\Sdk\Model\ExtractionTypeModel;
use Gemina\Sdk\Model\UploadExtractionTypeEnum;
use Gemina\Sdk\UrlSource;

// The backend's versioned invoice sample: checked in once at the repo root for
// the file scenarios, and served at SAMPLE_URL for the URL scenario.
const SAMPLE_FILE = __DIR__ . '/../../../testdata/sample-invoice-1.png';
const SAMPLE_SHA256 = 'bc4e5b26c350c31d2c1891964205b820e2131a9ed5ad44f28b2ef936953e1dc9';
const SAMPLE_URL = 'https://api.gemina.co/api/v1/users/tutorial-samples/invoice/2/sample-invoice-1.png';
const SAMPLE_CONTENT_TYPE = 'image/png';

/** An assertion of this smoke did not hold. */
final class SmokeFailure extends \RuntimeException
{
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new SmokeFailure($message);
    }
}

/** The sample's path, after checking its bytes against the recorded digest. */
function verifiedSample(): string
{
    $digest = hash_file('sha256', SAMPLE_FILE);
    check($digest === SAMPLE_SHA256, sprintf('%s sha256 is %s, expected %s', SAMPLE_FILE, var_export($digest, true), SAMPLE_SHA256));

    return SAMPLE_FILE;
}

function checkContentType(DocumentProcessingResultOutDTO $result): void
{
    $contentType = $result->getMeta()?->getContentType();
    check(
        $contentType === SAMPLE_CONTENT_TYPE,
        sprintf('meta.contentType is %s, expected %s', var_export($contentType, true), SAMPLE_CONTENT_TYPE),
    );
}

/**
 * Every requested type must be named on the result: a terminal status alone
 * would also pass if the server had kept only one of them.
 *
 * @param string[] $expected ExtractionTypeModel values
 */
function checkExtractionTypes(DocumentProcessingResultOutDTO $result, array $expected): void
{
    $got = array_map(
        static fn ($extraction) => (string) $extraction->getMeta()->getExtractionType(),
        $result->getData()?->getExtractions() ?? [],
    );
    foreach ($expected as $type) {
        check(in_array($type, $got, true), sprintf('result has no %s extraction (got [%s])', $type, implode(', ', $got)));
    }
}

/** One file, two extraction types: each must reach the server as its own value. */
function twoTypesScenario(GeminaClient $client): void
{
    echo "two-types: uploading the sample invoice (invoice_headers, invoice_line_items) ...\n";
    $result = $client->processDocument(
        verifiedSample(),
        [UploadExtractionTypeEnum::INVOICE_HEADERS, UploadExtractionTypeEnum::INVOICE_LINE_ITEMS],
    );
    printf("two-types: documentId=%s status=%s\n", $result->getMeta()?->getDocumentId(), $result->getStatus());
    checkContentType($result);
    checkExtractionTypes($result, [ExtractionTypeModel::INVOICE_HEADERS, ExtractionTypeModel::INVOICE_LINE_ITEMS]);
}

function urlUploadScenario(GeminaClient $client): void
{
    printf("url-upload: submitting %s (invoice_headers) ...\n", SAMPLE_URL);
    $result = $client->processDocument(new UrlSource(SAMPLE_URL), [UploadExtractionTypeEnum::INVOICE_HEADERS]);
    printf("url-upload: documentId=%s status=%s\n", $result->getMeta()?->getDocumentId(), $result->getStatus());
    checkContentType($result);
    checkExtractionTypes($result, [ExtractionTypeModel::INVOICE_HEADERS]);
}

const SCENARIOS = [
    ['GEMINA_SMOKE_TWO_TYPES', 'two-types', 'twoTypesScenario'],
    ['GEMINA_SMOKE_URL_UPLOAD', 'url-upload', 'urlUploadScenario'],
];

$baseUrl = getenv('GEMINA_BASE_URL');
$apiKey = getenv('GEMINA_API_KEY');

if ($apiKey === false || $apiKey === '') {
    fwrite(STDERR, "GEMINA_API_KEY is not set\n");
    exit(1);
}

if ($baseUrl === false || $baseUrl === '') {
    $baseUrl = GeminaClient::DEFAULT_BASE_URL;
}

try {
    $client = new GeminaClient($apiKey, $baseUrl);
    $status = $client->retrieval()->retrievalStatus();

    printf(
        "retrieval status OK — baseUrl=%s indexedDocuments=%s servedAt=%s\n",
        $baseUrl,
        var_export($status->getIndexedDocuments(), true),
        $status->getServedAt() instanceof \DateTimeInterface
            ? $status->getServedAt()->format(DATE_ATOM)
            : 'n/a',
    );

    $history = $client->chat()->listChatSessions(0, 2);
    printf(
        "chat history OK — count=%d sessions=%d\n",
        $history->getCount(),
        count($history->getSessions()),
    );

    foreach (SCENARIOS as [$flag, $name, $scenario]) {
        $value = getenv($flag);
        if ($value !== false && $value !== '') {
            $scenario($client);
            printf("scenario %s: OK\n", $name);
        }
    }
    exit(0);
} catch (SmokeFailure $e) {
    fwrite(STDERR, sprintf("Smoke test failed: %s\n", $e->getMessage()));
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, sprintf("Smoke test failed: %s: %s\n", get_class($e), $e->getMessage()));
    exit(1);
}
