<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Unit;

use Fedoseev\Hindsight\Exceptions\ApiException;
use Fedoseev\Hindsight\Exceptions\ConnectionException;
use Fedoseev\Hindsight\Exceptions\UnexpectedResponseException;
use Fedoseev\Hindsight\Hindsight;
use Fedoseev\Hindsight\Tests\Support\FakeHttpClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\MultipartStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

final class KnowledgeFileUploadLifecycleTest extends TestCase
{
    /** @param class-string<Throwable>|null $exceptionClass */
    #[DataProvider('outcomes')]
    public function test_it_closes_files_when_requests_or_exceptions_are_retained(string $outcome, ?string $exceptionClass): void
    {
        $paths = [
            __DIR__.'/../../examples/fixtures/atlas-manual.pdf',
            __DIR__.'/../Fixtures/knowledge-bank/atlas-warranty.md',
        ];
        $before = array_map(self::openFiles(...), $paths);
        $queued = ['document_ids' => ['manual', 'warranty'], 'operation_ids' => ['op', 'op'], 'unchanged_document_ids' => []];
        $sentBodies = [];
        $handler = static function (RequestInterface $request) use ($outcome, $queued, &$sentBodies): Response|ConnectException {
            if ($outcome === 'network') {
                $request->getBody()->read(32);

                return new ConnectException('Upload interrupted.', $request);
            }

            $sentBodies[] = (string) $request->getBody();
            if ($outcome === 'already-closed') {
                $request->getBody()->close();
            }

            return match ($outcome) {
                'http' => new Response(503, [], '{"detail":"Unavailable"}'),
                'invalid-response' => new Response(200, [], 'unexpected text'),
                'response-read' => new Response(200, [], FnStream::decorate(Utils::streamFor(''), [
                    '__toString' => static fn (): string => throw new RuntimeException('Response interrupted.'),
                ])),
                default => new Response(202, [], json_encode($queued, JSON_THROW_ON_ERROR)),
            };
        };
        $history = [];
        $stack = HandlerStack::create(new MockHandler(array_fill(0, 12, $handler)));
        $stack->push(Middleware::history($history));
        $client = new Hindsight('http://hindsight.test', httpClient: new Client(['handler' => $stack]));
        // A recorded network exception can also keep the original request alive.
        $errors = [];

        try {
            for ($attempt = 0; $attempt < 12; $attempt++) {
                $error = null;
                $result = null;
                try {
                    $result = $client->ingestKnowledgeFiles('manuals', [
                        ['path' => $paths[0], 'document_id' => 'manual'],
                        ['path' => $paths[1], 'document_id' => 'warranty'],
                    ]);
                } catch (Throwable $error) {
                    $errors[] = $error;
                }

                if ($exceptionClass === null) {
                    $this->assertNull($error);
                    $this->assertSame($queued, $result);
                } else {
                    $this->assertInstanceOf($exceptionClass, $error);
                    if ($error instanceof ApiException) {
                        $this->assertSame(503, $error->statusCode);
                    }
                }
            }

            $this->assertCount(12, $history);
            if ($outcome !== 'network') {
                $this->assertCount(12, $sentBodies);
                foreach ($sentBodies as $body) {
                    $this->assertStringContainsString('%PDF-1.4', $body);
                    $this->assertStringContainsString('Spare Atlas filters', $body);
                }
            }
            $this->assertSame($before, array_map(self::openFiles(...), $paths), 'Completed uploads kept local files open.');
        } finally {
            foreach ($history as $entry) {
                $entry['request']->getBody()->close();
            }
        }
    }

    /** @return iterable<string, array{string, class-string<Throwable>|null}> */
    public static function outcomes(): iterable
    {
        yield 'success' => ['success', null];
        yield 'HTTP error' => ['http', ApiException::class];
        yield 'interrupted upload' => ['network', ConnectionException::class];
        yield 'invalid response' => ['invalid-response', UnexpectedResponseException::class];
        yield 'response read failure' => ['response-read', ConnectionException::class];
        yield 'client already closed the body' => ['already-closed', null];
    }

    public function test_it_closes_files_when_metadata_cannot_be_encoded(): void
    {
        $path = __DIR__.'/../../examples/fixtures/atlas-manual.pdf';
        $before = self::openFiles($path);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        $client = new Hindsight('http://hindsight.test', httpClient: new Client(['handler' => $stack]));
        $this->expectException(JsonException::class);
        try {
            $client->ingestKnowledgeFiles('manuals', [['path' => $path, 'document_id' => "invalid\xff"]]);
        } finally {
            $this->assertSame([], $history);
            $this->assertSame($before, self::openFiles($path));
        }
    }

    public function test_a_generic_request_keeps_a_caller_owned_body_open(): void
    {
        $path = __DIR__.'/../../examples/fixtures/atlas-manual.pdf';
        $file = fopen($path, 'rb');
        $this->assertIsResource($file);
        $body = new MultipartStream([['name' => 'files', 'filename' => 'manual.pdf', 'contents' => $file]]);
        $http = new FakeHttpClient;
        $http->json(['accepted' => true]);
        $client = new Hindsight('http://hindsight.test', httpClient: $http);

        try {
            $this->assertSame(['accepted' => true], $client->request('POST', '/upload', $body));
            $this->assertIsResource($file);
            $body->rewind();
            $this->assertStringContainsString('%PDF-1.4', $body->getContents());
        } finally {
            $body->close();
        }
    }

    private static function openFiles(string $path): int
    {
        $count = 0;
        foreach (get_resources('stream') as $stream) {
            $uri = stream_get_meta_data($stream)['uri'] ?? null;
            if (is_string($uri) && realpath($uri) === realpath($path)) {
                $count++;
            }
        }

        return $count;
    }
}
