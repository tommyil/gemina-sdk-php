<?php

declare(strict_types=1);

namespace Gemina\Sdk\Tests;

use Psr\Http\Message\RequestInterface;

/**
 * Reads a captured multipart/form-data request back into its parts, for the
 * wire tests.
 */
trait MultipartParts
{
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
}
