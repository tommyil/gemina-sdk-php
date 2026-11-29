<?php

declare(strict_types=1);

namespace Gemina\Sdk;

use GuzzleHttp\RequestOptions;

/**
 * The Guzzle send options a Configuration asks for: the debug stream, the
 * client certificate and its private key.
 *
 * The one implementation of the generated APIs' createHttpClientOption()
 * (the config/templates/php/api.mustache override delegates here), so
 * GeminaClient::sendRaw() sends with exactly the options a generated call
 * does.
 *
 * @internal
 */
final class HttpClientOptions
{
    /**
     * @throws \RuntimeException when the configured debug file can't be opened
     * @return array<string, mixed>
     */
    public static function fromConfiguration(Configuration $config): array
    {
        $options = [];
        if ($config->getDebug()) {
            $options[RequestOptions::DEBUG] = fopen($config->getDebugFile(), 'a');
            if (!$options[RequestOptions::DEBUG]) {
                throw new \RuntimeException('Failed to open the debug file: ' . $config->getDebugFile());
            }
        }

        if ($config->getCertFile()) {
            $options[RequestOptions::CERT] = $config->getCertFile();
        }

        if ($config->getKeyFile()) {
            $options[RequestOptions::SSL_KEY] = $config->getKeyFile();
        }

        return $options;
    }
}
