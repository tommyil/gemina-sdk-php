<?php

declare(strict_types=1);

namespace Gemina\Sdk\Tests\PHPStan;

use Gemina\Sdk\Model\AddExtractionsInDTO;
use Gemina\Sdk\Model\DocumentProcessingResultOutDTO;
use Gemina\Sdk\Model\ModelType;
use Gemina\Sdk\Model\ResponseStatus;
use Gemina\Sdk\Model\UploadExtractionTypeEnum;

/**
 * PHPStan probe, never run: a generated getter or setter for a property whose
 * schema references a string enum reads and takes the enum's string value
 * (the serializer passes the matched string, or the unknown sentinel), so
 * ordinary string code against it must pass static analysis. Its getter
 * reads string|null when the property is optional or nullable, or has no
 * default (a model built without it holds null, as a fresh
 * DocumentProcessingResultOutDTO's status does), and string only for a
 * required, non-nullable one with a default. Its setter takes string, or
 * string|null for an optional or nullable one. An array of them is
 * string[]|null (a model built without it holds null).
 * Analysed at level 9 by phpstan.neon.dist.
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

    /**
     * Required, but without a default: null-checked before string use, since
     * a model built without it holds null (strtolower() refuses null).
     */
    public static function lowered(DocumentProcessingResultOutDTO $result): string
    {
        $status = $result->getStatus();

        return $status === null ? 'unset' : strtolower($status);
    }

    /** A fresh model, from the public constructor: its status is null. */
    public static function freshLowered(): string
    {
        return self::lowered(new DocumentProcessingResultOutDTO());
    }

    /** Optional: null-checked before string use. */
    public static function logged(AddExtractionsInDTO $request): string
    {
        $modelType = $request->getModelType();

        return $modelType === null ? 'unset' : self::label($modelType);
    }

    public static function fast(AddExtractionsInDTO $request): bool
    {
        return $request->getModelType() === ModelType::VELOX;
    }

    public static function marked(DocumentProcessingResultOutDTO $result): DocumentProcessingResultOutDTO
    {
        return $result->setStatus(ResponseStatus::SUCCESS);
    }

    /** An array of them: null-checked before in_array(), which refuses null. */
    public static function asksForHeaders(AddExtractionsInDTO $request): bool
    {
        $types = $request->getExtractionTypes();

        return $types !== null && in_array(UploadExtractionTypeEnum::INVOICE_HEADERS, $types, true);
    }

    public static function headersOnly(AddExtractionsInDTO $request): AddExtractionsInDTO
    {
        return $request->setExtractionTypes([UploadExtractionTypeEnum::INVOICE_HEADERS]);
    }

    private static function label(string $value): string
    {
        return 'value: ' . $value;
    }
}
