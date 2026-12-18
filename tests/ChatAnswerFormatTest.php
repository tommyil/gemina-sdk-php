<?php

declare(strict_types=1);

namespace Gemina\Sdk\Tests;

use Gemina\Sdk\GeminaClient;
use Gemina\Sdk\Model\ChatMessageOutDTO;
use Gemina\Sdk\Model\ChatQueryInDTO;
use Gemina\Sdk\Model\ChatQueryOutDTO;
use Gemina\Sdk\Model\ChatTranscriptOutDTO;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * What spec 1.19.0 changed for callers, sent and read through a GeminaClient
 * whose Guzzle handler is a mock: answerFormat on the chat query, on its
 * answer and on each transcript message. The ids and the text are made up.
 */
final class ChatAnswerFormatTest extends TestCase
{
    private const SESSION_ID = '5b0c7d1e-3f2a-4c69-9d18-7a6e4b2c1f03';

    private const MARKDOWN_TABLE = "| Vendor | Total |\n| --- | --- |\n| Northwind Paper | 1,240.00 |";

    /** A ChatQueryOutDTO body with every property, answered in markdown. */
    private const MARKDOWN_ANSWER = [
        'createdAt' => null,
        'createdAtTimestamp' => null,
        'servedAt' => '2026-12-18T07:40:12.305118',
        'servedAtTimestamp' => 1797579612.305118,
        'answer' => self::MARKDOWN_TABLE,
        'answerFormat' => 'markdown',
        'confident' => true,
        'citations' => ['7f3a2b10-5c4d-4e6f-8a9b-0c1d2e3f4a5b'],
        'intent' => 'aggregation',
        'sessionId' => self::SESSION_ID,
    ];

    public function testAQueryThatAsksForMarkdownSendsAnswerFormatAndTheAnswerSaysItsFormat(): void
    {
        $history = [];
        $client = self::clientAnswering([self::MARKDOWN_ANSWER], $history);

        $reply = $client->chat()->chatQuery(new ChatQueryInDTO([
            'message' => 'Total by vendor?',
            'answer_format' => ChatQueryInDTO::ANSWER_FORMAT_MARKDOWN,
        ]));

        self::assertCount(1, $history);
        $request = self::request($history, 0);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/api/v1/chat/query', $request->getUri()->getPath());
        self::assertSame('test-api-key', $request->getHeaderLine('X-API-Key'));
        self::assertStringContainsString('"answerFormat":"markdown"', (string) $request->getBody());
        self::assertSame(['answerFormat' => 'markdown', 'message' => 'Total by vendor?'], self::sentJson($request));

        self::assertInstanceOf(ChatQueryOutDTO::class, $reply);
        self::assertSame('markdown', $reply->getAnswerFormat());
        self::assertSame(self::MARKDOWN_TABLE, $reply->getAnswer());
        self::assertSame(self::SESSION_ID, $reply->getSessionId());
    }

    public function testAQueryBuiltWithoutAnswerFormatSendsPlain(): void
    {
        $history = [];
        $client = self::clientAnswering([['answerFormat' => 'plain'] + self::MARKDOWN_ANSWER], $history);

        $reply = $client->chat()->chatQuery(new ChatQueryInDTO(['message' => 'Total by vendor?']));

        // The model fills in the spec's default and serializes it like a
        // value the caller set: every chat query carries the key, so the API
        // must know it (1.19.0 or later).
        self::assertSame(
            ['answerFormat' => 'plain', 'message' => 'Total by vendor?'],
            self::sentJson(self::request($history, 0)),
        );
        self::assertInstanceOf(ChatQueryOutDTO::class, $reply);
        self::assertSame('plain', $reply->getAnswerFormat());
    }

    public function testTheAnswerFormatIsReadAsTheStringSentAndAsPlainWithoutTheKey(): void
    {
        $older = self::MARKDOWN_ANSWER;
        unset($older['answerFormat']); // an API older than 1.19.0
        $history = [];
        $client = self::clientAnswering([['answerFormat' => 'html'] + self::MARKDOWN_ANSWER, $older], $history);

        $later = $client->chat()->chatQuery(new ChatQueryInDTO(['message' => 'Total by vendor?']));
        $withoutKey = $client->chat()->chatQuery(new ChatQueryInDTO(['message' => 'Total by vendor?']));

        self::assertCount(2, $history);
        self::assertInstanceOf(ChatQueryOutDTO::class, $later);
        self::assertInstanceOf(ChatQueryOutDTO::class, $withoutKey);
        // A plain string on purpose: not an enum, so a value added later is kept.
        self::assertSame('html', $later->getAnswerFormat());
        self::assertSame(self::MARKDOWN_TABLE, $later->getAnswer());
        // The model fills in the spec's default.
        self::assertSame('plain', $withoutKey->getAnswerFormat());
        self::assertSame(self::MARKDOWN_TABLE, $withoutKey->getAnswer());
    }

    public function testATranscriptReadsEachMessageFormatMarkdownPlainNullAndAMissingKey(): void
    {
        // A ChatTranscriptOutDTO body: a user message, a markdown answer, a
        // plain answer, and an answer stored before API 1.19.0, which has no key.
        $transcriptBody = [
            'createdAt' => null,
            'createdAtTimestamp' => null,
            'servedAt' => '2026-12-18T07:41:03.118204',
            'servedAtTimestamp' => 1797579663.118204,
            'session' => [
                'createdAt' => '2026-12-18T07:39:58.120044',
                'createdAtTimestamp' => 1797579598.120044,
                'id' => self::SESSION_ID,
                'title' => 'Spend by vendor',
                'endUserId' => null,
                'turnCount' => 3,
                'lastActivityAt' => '2026-12-18T07:40:12.301907',
                'resumable' => true,
                'purgeAt' => '2027-03-18T07:39:58.120044',
                'purgedAt' => null,
                'purgeReason' => null,
            ],
            'count' => 4,
            'messages' => [
                self::message('user', 'Total by vendor?', 0) + ['answerFormat' => null],
                self::message('assistant', '**Northwind Paper**: 1,240.00', 0) + ['answerFormat' => 'markdown'],
                self::message('assistant', 'Item A*B_2 costs 12.50', 1) + ['answerFormat' => 'plain'],
                self::message('assistant', 'Two invoices.', 2),
            ],
        ];
        $history = [];
        $client = self::clientAnswering([$transcriptBody], $history);

        $transcript = $client->chat()->getChatSession(self::SESSION_ID);

        $request = self::request($history, 0);
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/api/v1/chat/sessions/' . self::SESSION_ID, $request->getUri()->getPath());
        self::assertInstanceOf(ChatTranscriptOutDTO::class, $transcript);
        self::assertSame(
            [['user', 0, null], ['assistant', 0, 'markdown'], ['assistant', 1, 'plain'], ['assistant', 2, null]],
            array_map(
                static fn (ChatMessageOutDTO $msg): array => [$msg->getRole(), $msg->getTurnIndex(), $msg->getAnswerFormat()],
                $transcript->getMessages(),
            ),
        );
        self::assertSame('Item A*B_2 costs 12.50', $transcript->getMessages()[2]->getContent());
        self::assertSame(4, $transcript->getCount());
    }

    public function testTheConversationHelperDoesNotSetAnswerFormatSoItsTurnsSendPlain(): void
    {
        $plain = ['answer' => 'Northwind Paper: 1,240.00', 'answerFormat' => 'plain'] + self::MARKDOWN_ANSWER;
        $history = [];
        $client = self::clientAnswering([$plain, $plain], $history);
        $chat = $client->conversation(['endUserId' => 'eu-1']);

        $first = $chat->send('Total by vendor?');
        $chat->send('And the largest invoice?');

        self::assertCount(2, $history);
        foreach ([0, 1] as $turn) {
            self::assertSame('POST', self::request($history, $turn)->getMethod());
            self::assertSame('/api/v1/chat/query', self::request($history, $turn)->getUri()->getPath());
        }
        self::assertSame(
            ['answerFormat' => 'plain', 'endUserId' => 'eu-1', 'message' => 'Total by vendor?'],
            self::sentJson(self::request($history, 0)),
        );
        self::assertSame(
            [
                'answerFormat' => 'plain',
                'endUserId' => 'eu-1',
                'message' => 'And the largest invoice?',
                'sessionId' => self::SESSION_ID,
            ],
            self::sentJson(self::request($history, 1)),
        );
        self::assertSame('plain', $first->getAnswerFormat());
        self::assertSame(self::SESSION_ID, $chat->getSessionId());
    }

    /**
     * One transcript message with every property but answerFormat.
     *
     * @return array<string, mixed>
     */
    private static function message(string $role, string $content, int $turnIndex): array
    {
        $assistant = $role === 'assistant';

        return [
            'createdAt' => '2026-12-18T07:40:12.301907',
            'createdAtTimestamp' => 1797579612.301907,
            'role' => $role,
            'content' => $content,
            'turnIndex' => $turnIndex,
            'confident' => $assistant ? true : null,
            'citations' => $assistant ? [] : null,
            'intent' => $assistant ? 'aggregation' : null,
        ];
    }

    /**
     * An API-key client whose Guzzle handler records each request and answers
     * 200 with the next JSON body.
     *
     * @param list<array<string, mixed>> $bodies
     * @param array<int, array<string, mixed>> $history
     */
    private static function clientAnswering(array $bodies, array &$history): GeminaClient
    {
        $handlerStack = HandlerStack::create(new MockHandler(array_map(
            static fn (array $body): Response => new Response(
                200,
                ['Content-Type' => 'application/json'],
                (string) json_encode($body),
            ),
            $bodies,
        )));
        $handlerStack->push(Middleware::history($history));

        return new GeminaClient('test-api-key', 'https://api.example.invalid', [
            'httpClient' => new Client(['handler' => $handlerStack]),
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private static function request(array $history, int $index): RequestInterface
    {
        $request = $history[$index]['request'];
        self::assertInstanceOf(RequestInterface::class, $request);

        return $request;
    }

    /**
     * The whole JSON object sent, with its keys sorted.
     *
     * @return array<string, mixed>
     */
    private static function sentJson(RequestInterface $request): array
    {
        $sent = json_decode((string) $request->getBody(), true);
        self::assertIsArray($sent);
        ksort($sent);

        return $sent;
    }
}
