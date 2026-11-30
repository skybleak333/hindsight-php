<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Unit;

use Fedoseev\Hindsight\Exceptions\NotFoundException;
use Fedoseev\Hindsight\Exceptions\OperationFailedException;
use Fedoseev\Hindsight\Hindsight;
use Fedoseev\Hindsight\TagsMatch;
use Fedoseev\Hindsight\Testing\HindsightFake;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;

final class KnowledgeBanksTest extends ClientTestCase
{
    // The existing fixtures predate the 1.3 routes. The integration suite checks the live schema.
    protected bool $checkContract = false;

    private const PATH = '/v1/default/knowledge-banks';

    public function test_it_preserves_the_unread_original_file_and_response_headers(): void
    {
        $contents = "{\n  \"product\": \"Atlas\"\n}\n";
        $body = new NoSeekStream(Utils::streamFor($contents));
        $response = new Response(200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="atlas.json"',
        ], $body);
        $this->http->respond($response);

        $file = $this->hindsight->downloadKnowledgeDocument('product manuals', 'atlas#manual');

        $this->assertSent('GET', self::PATH.'/product%20manuals/documents/atlas%23manual/file');
        $request = $this->http->lastRequest();
        $this->assertSame('Bearer hsk_test', $request->getHeaderLine('Authorization'));
        $this->assertSame('*/*', $request->getHeaderLine('Accept'));
        $this->assertSame($response, $file);
        $this->assertSame('application/json', $file->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="atlas.json"', $file->getHeaderLine('Content-Disposition'));
        $this->assertSame(0, $file->getBody()->tell());
        $this->assertSame($contents, $file->getBody()->getContents());
    }

    public function test_it_requests_streaming_and_maps_guzzle_download_errors(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(404, ['Content-Type' => 'application/json'], '{"detail":"Original file not found"}'),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Hindsight('http://hindsight.test', httpClient: new GuzzleClient(['handler' => $stack]));

        try {
            $client->downloadKnowledgeDocument('manuals', 'missing');
            $this->fail('Expected a NotFoundException.');
        } catch (NotFoundException $exception) {
            $this->assertSame(404, $exception->statusCode);
            $this->assertSame(['detail' => 'Original file not found'], $exception->body);
        }

        $this->assertTrue($history[0]['options'][RequestOptions::STREAM]);
        $this->assertFalse($history[0]['options'][RequestOptions::HTTP_ERRORS]);
        $this->assertFalse($history[0]['options'][RequestOptions::ALLOW_REDIRECTS]);
    }

    public function test_the_fake_can_return_a_fresh_file_stream_on_each_download(): void
    {
        $fake = (new HindsightFake)->respondTo(
            'GET',
            self::PATH.'/manuals/documents/atlas/file',
            static fn (): Response => new Response(200, ['Content-Type' => 'application/pdf'], "%PDF-1.4\n"),
        );

        $first = $fake->downloadKnowledgeDocument('manuals', 'atlas');
        $this->assertSame('application/pdf', $first->getHeaderLine('Content-Type'));
        $this->assertSame("%PDF-1.4\n", $first->getBody()->getContents());
        $first->getBody()->close();

        $retry = $fake->downloadKnowledgeDocument('manuals', 'atlas');
        $this->assertSame("%PDF-1.4\n", $retry->getBody()->getContents());
    }

    public function test_it_manages_knowledge_banks_on_a_separate_path(): void
    {
        $bank = ['bank_id' => 'product-manuals', 'document_count' => 0];
        $this->http->json($bank);
        $this->assertSame($bank, $this->hindsight->createKnowledgeBank('product-manuals'));
        $this->assertSent('POST', self::PATH);
        $this->assertSame(['bank_id' => 'product-manuals'], $this->http->lastJson());

        $page = ['banks' => [$bank], 'total' => 2, 'limit' => 1, 'offset' => 1];
        $this->http->json($page);
        $this->assertSame($page, $this->hindsight->listKnowledgeBanks(search: 'product', limit: 1, offset: 1));
        $this->assertSent('GET', self::PATH.'?q=product&limit=1&offset=1');

        $this->http->json($bank);
        $this->assertSame($bank, $this->hindsight->getKnowledgeBank('product-manuals'));
        $this->assertSent('GET', self::PATH.'/product-manuals');

        $this->http->json(['deleted' => true]);
        $this->assertTrue($this->hindsight->deleteKnowledgeBank('product-manuals')['deleted']);
        $this->assertSent('DELETE', self::PATH.'/product-manuals');
    }

    public function test_it_ingests_markdown_synchronously_or_queues_it(): void
    {
        $items = [['document_id' => 'returns', 'text' => '# Returns', 'filename' => 'returns.md', 'tags' => ['approved']]];
        $complete = ['document_ids' => ['returns'], 'operation_ids' => [], 'unchanged_document_ids' => []];
        $this->http->json($complete);
        $this->assertSame($complete, $this->hindsight->ingestKnowledgeTexts('manuals', $items));
        $this->assertSent('POST', self::PATH.'/manuals/ingest');
        $this->assertSame(['items' => $items, 'async' => false], $this->http->lastJson());

        $queued = [...$complete, 'operation_ids' => ['op-1']];
        $this->http->json($queued, status: 202);
        $this->assertSame($queued, $this->hindsight->ingestKnowledgeTexts('manuals', $items, async: true));
        $this->assertSent('POST', self::PATH.'/manuals/ingest');
        $this->assertSame(['items' => $items, 'async' => true], $this->http->lastJson());
    }

    public function test_it_uploads_files_with_positionally_aligned_options(): void
    {
        $manual = __DIR__.'/../Fixtures/knowledge-bank/atlas-manual.pdf';
        $warranty = __DIR__.'/../Fixtures/knowledge-bank/atlas-warranty.md';
        $queued = ['document_ids' => ['generated-id', 'atlas-warranty'], 'operation_ids' => ['op-1', 'op-1'], 'unchanged_document_ids' => []];
        $this->http->json($queued, status: 202);

        $this->assertSame($queued, $this->hindsight->ingestKnowledgeFiles('product manuals', [
            ['path' => $manual],
            ['path' => $warranty, 'filename' => 'warranty.md', 'document_id' => 'atlas-warranty', 'tags' => ['approved'], 'strategy' => 'default'],
        ]));
        $this->assertSent('POST', self::PATH.'/product%20manuals/files/ingest');
        $request = $this->http->lastRequest();
        $this->assertSame('Bearer hsk_test', $request->getHeaderLine('Authorization'));
        $header = $request->getHeaderLine('Content-Type');
        $this->assertStringStartsWith('multipart/form-data; boundary=', $header);
        $boundary = substr($header, strlen('multipart/form-data; boundary='));
        $parts = explode('--'.$boundary, (string) $request->getBody());
        $this->assertCount(5, $parts);
        $this->assertStringContainsString('name="files"; filename="atlas-manual.pdf"', $parts[1]);
        $this->assertStringContainsString("\r\n\r\n%PDF-1.4", $parts[1]);
        $this->assertStringContainsString('name="files"; filename="warranty.md"', $parts[2]);
        $this->assertStringContainsString('Spare Atlas filters', $parts[2]);
        $this->assertStringContainsString('name="request"', $parts[3]);
        $this->assertJsonStringEqualsJsonString(
            '{"files":[{},{"document_id":"atlas-warranty","tags":["approved"],"strategy":"default"}]}',
            trim(explode("\r\n\r\n", $parts[3], 2)[1]),
        );
    }

    public function test_it_omits_the_options_field_when_using_all_defaults(): void
    {
        $this->http->json(['document_ids' => ['generated-id']], status: 202);
        $this->hindsight->ingestKnowledgeFiles('manuals', [['path' => __DIR__.'/../Fixtures/knowledge-bank/atlas-warranty.md']]);

        $body = (string) $this->http->lastRequest()->getBody();
        $this->assertStringContainsString('name="files"; filename="atlas-warranty.md"', $body);
        $this->assertStringNotContainsString('name="request"', $body);
    }

    public function test_it_rejects_unreadable_files_before_sending_the_batch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Knowledge file 1 must be a readable local file.');

        try {
            $this->hindsight->ingestKnowledgeFiles('manuals', [
                ['path' => __DIR__.'/../Fixtures/knowledge-bank/atlas-warranty.md'],
                ['path' => __DIR__.'/../Fixtures/knowledge-bank/missing.pdf'],
            ]);
        } finally {
            $this->assertSame([], $this->http->requests);
        }
    }

    public function test_it_rejects_invalid_multipart_filenames_before_sending(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Knowledge file 0 needs a filename');

        try {
            $this->hindsight->ingestKnowledgeFiles('manuals', [[
                'path' => __DIR__.'/../Fixtures/knowledge-bank/atlas-warranty.md',
                'filename' => "invalid\nname.md",
            ]]);
        } finally {
            $this->assertSame([], $this->http->requests);
        }
    }

    public function test_it_searches_with_document_filters_and_keeps_source_fields(): void
    {
        $result = ['results' => [[
            'document_id' => 'returns',
            'filename' => 'returns.md',
            'index' => 0,
            'text' => 'Fourteen days.',
            'document_url' => self::PATH.'/manuals/documents/returns/file',
        ]], 'trace' => null];
        $this->http->json($result);
        $this->assertSame($result, $this->hindsight->searchKnowledgeBank(
            'manuals', 'Returns?', maxTokens: 512, tags: ['approved'], tagsMatch: TagsMatch::AllStrict,
            documentIds: ['returns'], options: ['enable_reranking' => false],
        ));
        $this->assertSent('POST', self::PATH.'/manuals/search');
        $this->assertSame([
            'query' => 'Returns?', 'max_tokens' => 512, 'tags' => ['approved'],
            'tags_match' => 'all_strict', 'document_ids' => ['returns'], 'enable_reranking' => false,
        ], $this->http->lastJson());
    }

    public function test_it_lists_reads_and_deletes_source_documents(): void
    {
        $path = self::PATH.'/manuals/documents';
        $page = ['documents' => [['document_id' => 'returns 2', 'status' => 'ready']], 'total' => 1];
        $this->http->json($page);
        $this->assertSame($page, $this->hindsight->listKnowledgeDocuments(
            'manuals', search: 'returns', status: 'ready', mediaType: 'text', tags: ['a', 'b'], limit: 5, offset: 0,
        ));
        $this->assertSent('GET', $path.'?q=returns&status=ready&media_type=text&tags=a&tags=b&limit=5&offset=0');

        $detail = [...$page['documents'][0], 'passages' => [['index' => 0, 'text' => 'Fourteen days.']]];
        $this->http->json($detail);
        $this->assertSame($detail, $this->hindsight->getKnowledgeDocument('manuals', 'returns 2'));
        $this->assertSent('GET', $path.'/returns%202');

        $this->http->json(['deleted' => true]);
        $this->assertTrue($this->hindsight->deleteKnowledgeDocument('manuals', 'returns 2')['deleted']);
        $this->assertSent('DELETE', $path.'/returns%202');
    }

    public function test_it_polls_the_knowledge_bank_operation_to_completion(): void
    {
        $this->http
            ->json(['operation_id' => 'op-1', 'status' => 'processing'])
            ->json(['operation_id' => 'op-1', 'status' => 'completed']);
        $operation = $this->hindsight->waitForKnowledgeBankOperation('manuals', 'op-1', timeout: 5, interval: 0.001);

        $this->assertTrue($operation->isCompleted());
        $this->assertSame('op-1', $operation->id);
        $this->assertCount(2, $this->http->requests);
        foreach ($this->http->requests as $request) {
            $this->assertSame('GET', $request->getMethod());
            $this->assertSame(self::PATH.'/manuals/operations/op-1', $request->getUri()->getPath());
        }
    }

    public function test_it_reports_failed_knowledge_ingests(): void
    {
        $this->http->json(['operation_id' => 'op-1', 'status' => 'failed', 'error_message' => 'Indexing failed']);

        $this->expectException(OperationFailedException::class);
        $this->expectExceptionMessage('Indexing failed');

        $this->hindsight->waitForKnowledgeBankOperation('manuals', 'op-1');
    }
}
