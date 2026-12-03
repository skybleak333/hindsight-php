<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Integration;

use Fedoseev\Hindsight\Exceptions\DocumentDownloadException;
use Fedoseev\Hindsight\Hindsight;
use Fedoseev\Hindsight\TagsMatch;
use Fedoseev\Hindsight\Testing\FakeServer;
use Fedoseev\Hindsight\Tests\Support\ContractCheckingClient;
use Fedoseev\Hindsight\Tests\Support\OpenApiContract;
use PHPUnit\Framework\TestCase;

final class KnowledgeBanksTest extends TestCase
{
    use UsesRealHindsight;

    public function test_it_indexes_searches_and_removes_a_source_document(): void
    {
        if (getenv('HINDSIGHT_TEST_KNOWLEDGE_BANKS') !== '1') {
            $this->markTestSkipped('Enable this test with a Hindsight 1.3 server.');
        }

        $this->connectToHindsight();
        $this->hindsight->request('GET', '/openapi.json');
        $spec = $this->recorder->lastBody();
        $this->assertIsObject($spec);
        $contract = OpenApiContract::fromDocument($spec);
        $bank = 'hindsight-php-knowledge-'.bin2hex(random_bytes(6));
        $created = $this->hindsight->createKnowledgeBank($bank);

        try {
            $this->assertLastExchange($contract);
            $this->assertSame($bank, $created['bank_id']);
            $banks = $this->hindsight->listKnowledgeBanks(search: $bank, limit: 5);
            $this->assertLastExchange($contract);
            $this->assertSame([$bank], array_column($banks['banks'], 'bank_id'));

            $queued = $this->hindsight->ingestKnowledgeTexts($bank, [[
                'document_id' => 'atlas-returns',
                'filename' => 'atlas-returns.md',
                'text' => 'Atlas kettles can be returned within fourteen days of delivery.',
                'tags' => ['approved'],
            ]], async: true);
            $this->assertLastExchange($contract, status: 202);
            $this->assertSame(['atlas-returns'], $queued['document_ids']);
            $this->assertCount(1, $queued['operation_ids']);
            $operation = $this->hindsight->waitForKnowledgeBankOperation($bank, $queued['operation_ids'][0], timeout: 60);
            $this->assertLastExchange($contract);
            $this->assertTrue($operation->isCompleted());

            $details = $this->hindsight->getKnowledgeDocument($bank, 'atlas-returns');
            $this->assertLastExchange($contract);
            $this->assertSame('ready', $details['status']);
            $this->assertSame('atlas-returns', $details['document_id']);
            $documents = $this->hindsight->listKnowledgeDocuments($bank, status: 'ready', tags: ['approved'], limit: 5);
            $this->assertLastExchange($contract);
            $this->assertSame(['atlas-returns'], array_column($documents['documents'], 'document_id'));

            $search = fn (): array => $this->hindsight->searchKnowledgeBank(
                $bank, 'How many days do I have to return an Atlas kettle?', maxTokens: 512, tags: ['approved'], tagsMatch: TagsMatch::AllStrict,
                documentIds: ['atlas-returns'], options: ['enable_reranking' => false],
            );
            $hits = $search();
            $this->assertLastExchange($contract);
            $this->assertNotEmpty($hits['results']);
            $this->assertSame('atlas-returns', $hits['results'][0]['document_id']);
            $this->assertSame('atlas-returns.md', $hits['results'][0]['filename']);
            $this->assertStringContainsString('fourteen days', $hits['results'][0]['text']);

            $revised = $this->hindsight->ingestKnowledgeTexts($bank, [[
                'document_id' => 'atlas-returns',
                'filename' => 'atlas-returns.md',
                'text' => 'Atlas kettles can be returned within thirty days of delivery.',
                'tags' => ['approved'],
            ]]);
            $this->assertLastExchange($contract);
            $this->assertSame(['atlas-returns'], $revised['document_ids']);
            $this->assertSame([], $revised['operation_ids']);
            $hits = $search();
            $this->assertLastExchange($contract);
            $this->assertCount(1, $hits['results']);
            $this->assertSame('atlas-returns', $hits['results'][0]['document_id']);
            $this->assertStringContainsString('thirty days', $hits['results'][0]['text']);

            $deleted = $this->hindsight->deleteKnowledgeDocument($bank, 'atlas-returns');
            $this->assertLastExchange($contract);
            $this->assertTrue($deleted['deleted']);
            $this->assertSame(0, $this->hindsight->getKnowledgeBank($bank)['document_count']);
            $this->assertLastExchange($contract);
        } finally {
            $deletedBank = $this->hindsight->deleteKnowledgeBank($bank);
        }

        $this->assertLastExchange($contract);
        $this->assertTrue($deletedBank['deleted']);
    }

    private function assertLastExchange(OpenApiContract $contract, int $status = 200): void
    {
        $request = $this->recorder->lastRequest();
        $contract->assertRequest($request);
        $contract->assertServerResponse($request->getMethod(), $request->getUri()->getPath(), $this->recorder->lastBody(), $status);
    }

    public function test_it_uploads_a_file_batch_and_finds_the_original_pdf_page(): void
    {
        if (getenv('HINDSIGHT_TEST_KNOWLEDGE_BANKS') !== '1') {
            $this->markTestSkipped('Enable this test with a Hindsight 1.3 server.');
        }
        $this->connectToHindsight();
        $this->hindsight->request('GET', '/openapi.json');
        $spec = $this->recorder->lastBody();
        $this->assertIsObject($spec);
        $contract = OpenApiContract::fromDocument($spec);

        $bank = 'hindsight-php-knowledge-files-'.bin2hex(random_bytes(6));
        $this->hindsight->createKnowledgeBank($bank);
        $files = [
            ['path' => __DIR__.'/../../examples/fixtures/atlas-manual.pdf', 'document_id' => 'atlas-manual', 'tags' => ['approved']],
            ['path' => __DIR__.'/../Fixtures/knowledge-bank/atlas-warranty.md', 'document_id' => 'atlas-warranty'],
        ];
        try {
            $queued = $this->hindsight->ingestKnowledgeFiles($bank, $files);
            $request = $this->recorder->lastRequest();
            $contract->assertServerResponse('POST', $request->getUri()->getPath(), $this->recorder->lastBody(), 202);
            $this->assertSame(['atlas-manual', 'atlas-warranty'], $queued['document_ids']);
            $this->assertCount(2, $queued['operation_ids']);
            $this->assertSame($queued['operation_ids'][0], $queued['operation_ids'][1]);
            $this->assertTrue($this->hindsight->waitForKnowledgeBankOperation($bank, $queued['operation_ids'][0], timeout: 60)->isCompleted());
            $this->assertSame('ready', $this->hindsight->getKnowledgeDocument($bank, 'atlas-warranty')['status']);

            $search = fn (): array => $this->hindsight->searchKnowledgeBank(
                $bank,
                'How many days do I have to return my Atlas kettle?',
                tags: ['approved'],
                tagsMatch: TagsMatch::AllStrict,
                documentIds: ['atlas-manual'],
                options: ['enable_reranking' => false],
            )['results'];
            $hits = $search();
            $this->assertLastExchange($contract);
            $this->assertNotEmpty($hits);
            $this->assertSame('atlas-manual', $hits[0]['document_id']);
            $this->assertSame('atlas-manual.pdf', $hits[0]['filename']);
            $this->assertSame(2, $hits[0]['page']);
            $this->assertStringContainsString('fourteen days', $hits[0]['text']);
            $this->assertStringEndsWith('/documents/atlas-manual/file', $hits[0]['document_url']);
            $original = $this->hindsight->downloadKnowledgeDocument($bank, $hits[0]['document_id']);
            $this->assertSame($hits[0]['document_url'], $this->recorder->lastRequest()->getUri()->getPath());
            $this->assertSame('application/pdf', $original->getHeaderLine('Content-Type'));
            $expected = file_get_contents($files[0]['path']);
            $this->assertIsString($expected);
            $this->assertSame($expected, $original->getBody()->getContents());
            $original->getBody()->close();

            $destination = tempnam(sys_get_temp_dir(), 'hindsight-original-');
            $this->assertIsString($destination);
            try {
                $digest = hash('sha256', $expected);
                $this->hindsight->downloadKnowledgeDocumentToFile($bank, 'atlas-manual', $destination, $digest);
                $this->assertSame($expected, file_get_contents($destination));

                $unchanged = $this->hindsight->ingestKnowledgeFiles($bank, $files);
                $this->assertSame(['atlas-manual', 'atlas-warranty'], $unchanged['unchanged_document_ids']);
                $this->assertSame([], $unchanged['operation_ids']);

                $replacement = __DIR__.'/../../examples/fixtures/atlas-manual-revised.pdf';
                $updated = $this->hindsight->ingestKnowledgeFiles($bank, [[
                    ...$files[0], 'path' => $replacement, 'filename' => 'atlas-manual.pdf',
                ]]);
                $this->assertSame(['atlas-manual'], $updated['document_ids']);
                $this->assertCount(1, $updated['operation_ids']);
                $this->assertTrue($this->hindsight->waitForKnowledgeBankOperation($bank, $updated['operation_ids'][0])->isCompleted());
                $revisedHit = $search()[0];
                $this->assertSame($hits[0]['document_url'], $revisedHit['document_url']);
                $this->assertSame(2, $revisedHit['page']);
                $this->assertStringContainsString('eighteen days', $revisedHit['text']);

                try {
                    $this->hindsight->downloadKnowledgeDocumentToFile($bank, 'atlas-manual', $destination, $digest);
                    $this->fail('The replaced source matched the stale digest.');
                } catch (DocumentDownloadException $exception) {
                    $this->assertStringStartsWith('SHA-256 mismatch', $exception->getMessage());
                }
                $this->assertSame($expected, file_get_contents($destination));

                $revised = file_get_contents($replacement);
                $this->assertIsString($revised);
                $this->hindsight->downloadKnowledgeDocumentToFile($bank, 'atlas-manual', $destination, hash('sha256', $revised));
                $this->assertSame($revised, file_get_contents($destination));
            } finally {
                unlink($destination);
            }
        } finally {
            $this->hindsight->deleteKnowledgeBank($bank);
        }
    }

    public function test_the_fake_matches_text_document_replacements_and_filters(): void
    {
        if (getenv('HINDSIGHT_TEST_KNOWLEDGE_BANKS') !== '1') {
            $this->markTestSkipped('Enable this test with a Hindsight 1.3 server.');
        }

        $this->connectToHindsight();
        $this->hindsight->request('GET', '/openapi.json');
        $spec = $this->recorder->lastBody();
        $this->assertIsObject($spec);
        $contract = OpenApiContract::fromDocument($spec);
        $fake = new Hindsight('http://hindsight.test', httpClient: new ContractCheckingClient(new FakeServer, $contract));

        foreach ([$this->hindsight, $fake] as $client) {
            $this->assertTrue($client->version()['features']['knowledge_banks']);
            $bank = 'hindsight-php-knowledge-'.bin2hex(random_bytes(6));
            $document = ['document_id' => 'returns', 'text' => 'Atlas kettles can be returned within fourteen days.', 'tags' => ['approved', 'public']];
            $client->createKnowledgeBank($bank);
            try {
                $client->ingestKnowledgeTexts($bank, [
                    $document,
                    ['document_id' => 'draft', 'text' => 'Atlas kettles can be returned within seven days.', 'tags' => ['draft']],
                ]);
                $unchanged = $client->ingestKnowledgeTexts($bank, [[...$document, 'tags' => ['public', 'approved']]], async: true);
                $this->assertSame(['returns'], $unchanged['unchanged_document_ids']);
                $this->assertSame([], $unchanged['operation_ids']);

                $updated = $client->ingestKnowledgeTexts($bank, [[...$document, 'text' => 'Atlas kettles can be returned within thirty days.']], async: true);
                $this->assertTrue($client->waitForKnowledgeBankOperation($bank, $updated['operation_ids'][0])->isCompleted());
                $hits = $client->searchKnowledgeBank($bank, 'How many days to return an Atlas kettle?', tags: ['approved'], tagsMatch: TagsMatch::AllStrict)['results'];

                $this->assertSame(['returns'], array_column($hits, 'document_id'));
                $this->assertSame(['returns.md'], array_column($hits, 'filename'));
                $this->assertSame([0], array_column($hits, 'index'));
                $this->assertSame(['Atlas kettles can be returned within thirty days.'], array_column($hits, 'text'));

                $client->deleteKnowledgeDocument($bank, 'returns');
                $this->assertSame(['draft'], array_column($client->listKnowledgeDocuments($bank)['documents'], 'document_id'));
            } finally {
                $client->deleteKnowledgeBank($bank);
            }
        }
    }
}
