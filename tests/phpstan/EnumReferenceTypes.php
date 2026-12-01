<?php

declare(strict_types=1);

namespace Gemina\Sdk\Tests\PHPStan;

use Gemina\Sdk\Model\AddExtractionsInDTO;
use Gemina\Sdk\Model\DocumentProcessingResultOutDTO;
use Gemina\Sdk\Model\ResponseStatus;
use Gemina\Sdk\Model\UploadExtractionTypeEnum;

/**
 * PHPStan probe, never run: a generated getter or setter for a property whose
 * schema references a string enum reads and takes the enum's string value
 * (the serializer passes the matched string, or the unknown sentinel), so
 * ordinary string code against it must pass static analysis. Analysed at
 * level 9 by phpstan.neon.dist.
 */
final class EnumReferenceTypes
{
    public static function statusText(DocumentProcessingResultOutDTO $result): string
    {
        return (string) $result->getStatus();
    }

    public static function failed(DocumentProcessingResultOutDTO $result): bool
    {
        return $result->getStatus() === ResponseStatus::FAILED;
    }

    public static function finished(DocumentProcessingResultOutDTO $result): bool
    {
        return in_array($result->getStatus(), [ResponseStatus::SUCCESS, ResponseStatus::PARTIAL, ResponseStatus::_EMPTY], true);
    }

    public static function logged(DocumentProcessingResultOutDTO $result): string
    {
        $status = $result->getStatus();

        return $status === null ? 'unset' : self::label($status);
    }

    public static function marked(DocumentProcessingResultOutDTO $result): DocumentProcessingResultOutDTO
    {
        return $result->setStatus(ResponseStatus::SUCCESS);
    }

    public static function asksForHeaders(AddExtractionsInDTO $request): bool
    {
        return in_array(UploadExtractionTypeEnum::INVOICE_HEADERS, $request->getExtractionTypes(), true);
    }

    public static function headersOnly(AddExtractionsInDTO $request): AddExtractionsInDTO
    {
        return $request->setExtractionTypes([UploadExtractionTypeEnum::INVOICE_HEADERS]);
    }

    private static function label(string $status): string
    {
        return 'status: ' . $status;
    }
}
