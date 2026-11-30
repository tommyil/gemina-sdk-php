<?php

declare(strict_types=1);

namespace Gemina\Sdk;

/**
 * The file name and type of an uploaded file's multipart part.
 *
 * Used by GeminaClient's file submit and by every generated multipart
 * operation (the config/templates/php/api.mustache override), so both name
 * and type a file the same way.
 *
 * @internal
 */
final class UploadPart
{
    /**
     * The part type for each file extension the API accepts. Mirrors the
     * backend's supported formats (gemina-api-v2
     * src/app/common/media/formats.py); keep the two in step. Guzzle's own
     * lookup, used for any other extension, lacks some of these (".hif"
     * everywhere; ".heic", ".heif" and ".avif" on guzzlehttp/psr7 1.x).
     */
    private const MEDIA_TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'heic' => 'image/heic',
        'hif' => 'image/heic',
        'heif' => 'image/heif',
        'avif' => 'image/avif',
    ];

    /**
     * The Guzzle multipart part options for $file: its 'filename', and its
     * Content-Type 'headers' when the extension is one the API accepts
     * (otherwise Guzzle types the part from the filename, as before).
     *
     * The name is the basename of the path the caller opened, so a symlink is
     * sent under its own name rather than its target's; the bytes still come
     * from the resolved path.
     *
     * @return array{filename: string, headers?: array{Content-Type: string}}
     */
    public static function fields(\SplFileObject $file): array
    {
        $name = basename($file->getPathname());
        // Guzzle treats the filename "0" as missing (empty()) and falls back
        // to the stream's URI, the resolved path. Its own basename() turns
        // "./0" back into "0".
        $fields = ['filename' => $name === '0' ? './0' : $name];

        $type = self::MEDIA_TYPES[Ascii::toLower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        if ($type !== null) {
            $fields['headers'] = ['Content-Type' => $type];
        }

        return $fields;
    }
}
