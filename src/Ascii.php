<?php

declare(strict_types=1);

namespace Gemina\Sdk;

/**
 * ASCII-only case conversion for protocol tokens: header names, file
 * extensions.
 *
 * Before PHP 8.2, strtolower() follows LC_CTYPE. Under a single-byte Turkish
 * locale, "I" does not lower-case to "i", so "HIF" would not match "hif".
 * Only an application's setlocale() call changes LC_CTYPE; the environment
 * alone does not.
 *
 * @internal
 */
final class Ascii
{
    public static function toLower(string $text): string
    {
        return strtr($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }
}
