<?php

declare(strict_types=1);

namespace Gemina\Sdk\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * A Guzzle client with scripted JSON answers and a record of what was sent,
 * for tests that read and send through the real generated stack.
 */
trait GuzzleAnswering
{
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
}
