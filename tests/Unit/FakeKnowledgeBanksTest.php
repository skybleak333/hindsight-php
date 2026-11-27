<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Unit;

use Fedoseev\Hindsight\Exceptions\ApiException;
use Fedoseev\Hindsight\Exceptions\NotFoundException;
use Fedoseev\Hindsight\Responses\OperationStatus;
use Fedoseev\Hindsight\TagsMatch;
use Fedoseev\Hindsight\Testing\HindsightFake;
use LogicException;
use PHPUnit\Framework\TestCase;

final class FakeKnowledgeBanksTest extends TestCase
{
    public function test_it_keeps_text_documents_and_searches_with_source_filters(): void
    {
        $fake = new HindsightFake;
        $this->assertTrue($fake->version()['features']['knowledge_banks']);
        $created = $fake->createKnowledgeBank('support');
        $this->assertSame($created, $fake->createKnowledgeBank('support'));
        $this->assertSame(0, $created['document_count']);
        $this->assertSame([], $fake->searchKnowledgeBank('support', 'returns')['results']);

        $fake->ingestKnowledgeTexts('support', [
            ['document_id' => 'returns v1', 'filename' => 'refunds.md', 'text' => 'Fourteen days.', 'tags' => ['approved']],
            ['document_id' => 'draft', 'text' => 'Seven days.', 'tags' => ['draft']],
            ['document_id' => 'untagged', 'text' => 'Returns are free.'],
        ]);

        $hits = $fake->searchKnowledgeBank('support', 'returns', tags: ['approved'], tagsMatch: TagsMatch::AllStrict);
        $this->assertSame(['returns v1'], array_column($hits['results'], 'document_id'));
        $this->assertSame('refunds.md', $hits['results'][0]['filename']);
        $this->assertSame(0, $hits['results'][0]['index']);
        $this->assertSame('Fourteen days.', $hits['results'][0]['text']);
        $this->assertSame('/v1/default/knowledge-banks/support/documents/returns%20v1/file', $hits['results'][0]['document_url']);
        $this->assertSame(['returns v1', 'untagged'], array_column($fake->searchKnowledgeBank('support', 'returns', tags: ['approved'])['results'], 'document_id'));
        $this->assertSame([], $fake->searchKnowledgeBank('support', 'returns', options: ['media_types' => ['image']])['results']);
        $this->assertSame(['draft'], array_column($fake->searchKnowledgeBank('support', 'returns', documentIds: ['draft'])['results'], 'document_id'));
        $fake->assertKnowledgeSearched('support', 5);
        $fake->assertKnowledgeSearched('support', fn (string $query, array $request): bool => $query === 'returns' && ($request['tags_match'] ?? null) === 'all_strict');

        $banks = $fake->listKnowledgeBanks(search: 'SUPPORT', limit: 1);
        $this->assertSame(1, $banks['total']);
        $this->assertSame(['text' => 3], $banks['banks'][0]['documents_by_media_type']);
        $documents = $fake->listKnowledgeDocuments('support', status: 'ready', tags: ['approved', 'draft'], limit: 1, offset: 1);
        $this->assertSame(2, $documents['total']);
        $this->assertCount(1, $documents['documents']);
        $this->assertSame('Fourteen days.', $fake->getKnowledgeDocument('support', 'returns v1')['passages'][0]['text']);
    }

    public function test_it_replaces_a_document_and_completes_queued_changes_once(): void
    {
        $fake = new HindsightFake;
        $fake->createKnowledgeBank('manuals');
        $fake->createKnowledgeBank('other');
        $doc = ['document_id' => 'returns', 'text' => 'Fourteen days.', 'tags' => ['public', 'approved']];

        $queued = $fake->ingestKnowledgeTexts('manuals', [$doc], async: true);
        $this->assertCount(1, $queued['operation_ids']);
        $operationId = $queued['operation_ids'][0];
        $operation = $fake->waitForKnowledgeBankOperation('manuals', $operationId);
        $this->assertTrue($operation->isCompleted());
        $this->assertSame('knowledge_ingest', $operation->type);
        $this->assertNotNull($operation->completedAt);
        $this->assertSame(OperationStatus::NotFound, $fake->getKnowledgeBankOperation('other', $operationId)->status);

        $retry = $fake->ingestKnowledgeTexts('manuals', [[...$doc, 'tags' => ['approved', 'public']]], async: true);
        $this->assertSame(['returns'], $retry['unchanged_document_ids']);
        $this->assertSame([], $retry['operation_ids']);
        $fake->ingestKnowledgeTexts('manuals', [[...$doc, 'text' => 'Thirty days.']]);
        $hits = $fake->searchKnowledgeBank('manuals', 'refund deadline')['results'];
        $this->assertSame(['Thirty days.'], array_column($hits, 'text'));
        $this->assertTrue($fake->deleteKnowledgeDocument('manuals', 'returns')['deleted']);
        $this->assertSame([], $fake->searchKnowledgeBank('manuals', 'refund deadline')['results']);
        $this->assertTrue($fake->deleteKnowledgeBank('manuals')['deleted']);

        $fake->createKnowledgeBank('manuals');
        $this->assertSame(OperationStatus::NotFound, $fake->getKnowledgeBankOperation('manuals', $operationId)->status);
    }

    public function test_it_does_not_create_a_knowledge_bank_when_searching(): void
    {
        $fake = new HindsightFake;

        try {
            $fake->searchKnowledgeBank('missing', 'returns');
            $this->fail('Expected a 404.');
        } catch (NotFoundException $exception) {
            $this->assertSame(['detail' => "knowledge bank 'missing' not found"], $exception->body);
        }
        $fake->assertKnowledgeSearched('missing', 1);
    }

    public function test_knowledge_and_memory_bank_ids_cannot_overlap(): void
    {
        $fake = new HindsightFake(['support' => ['Customer memory.']]);
        try {
            $fake->createKnowledgeBank('support');
            $this->fail('Expected a conflict.');
        } catch (ApiException $exception) {
            $this->assertSame(409, $exception->statusCode);
        }
        $fake->createKnowledgeBank('manuals');

        $this->expectExceptionMessage("'manuals' is a knowledge bank");
        $fake->retain('manuals', 'A fact.');
    }

    public function test_multimodal_search_requires_an_explicit_stub(): void
    {
        $fake = new HindsightFake;
        $fake->createKnowledgeBank('manuals');
        $this->expectException(LogicException::class);
        $fake->searchKnowledgeBank('manuals', options: ['query_image' => 'fixture']);
    }
}
