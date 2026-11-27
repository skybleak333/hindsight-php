<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Testing;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Psr7\Query;
use LogicException;
use Psr\Http\Message\ResponseInterface;

/** @internal The Knowledge Bank routes of FakeServer. */
trait SimulatesKnowledgeBanks
{
    private const KNOWLEDGE_BANKS = '/v1/default/knowledge-banks';

    private const KNOWLEDGE_PATH = '#^/v1/default/knowledge-banks/([^/]+)(?:/(ingest|search|documents|documents/[^/]+|operations/[^/]+))?$#';

    /**
     * @var array<string, array{created: string, documents: array<string, array{
     *     document_id: string, filename: string, text: string, tags: list<string>, created_at: string, updated_at: string
     * }>, operations: array<string, array{documents: list<string>, time: string}>}>
     */
    private array $knowledgeBanks = [];

    /** @param array<string, mixed> $body */
    private function knowledgeRequest(string $method, string $path, array $body, string $query): ?ResponseInterface
    {
        if ($path === self::KNOWLEDGE_BANKS) {
            return match ($method) {
                'POST' => $this->createFakeKnowledgeBank($body),
                'GET' => $this->listFakeKnowledgeBanks(Query::parse($query)),
                default => null,
            };
        }
        if (preg_match(self::KNOWLEDGE_PATH, $path, $match) !== 1) {
            return null;
        }

        $bank = rawurldecode($match[1]);
        [$resource, $encodedId] = array_pad(explode('/', $match[2] ?? '', 2), 2, '');
        $id = rawurldecode($encodedId);
        if ($method === 'POST' && $resource === 'search') {
            $this->record('knowledgeSearch', $bank, $body);
        }
        if ($method === 'GET' && $resource === 'operations'
            && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $id) !== 1) {
            return self::json(['detail' => "Invalid operation_id format: {$id}"], 400);
        }
        if (! isset($this->knowledgeBanks[$bank])) {
            return self::json(['detail' => "knowledge bank '{$bank}' not found"], 404);
        }

        return match (true) {
            $method === 'GET' && $resource === '' => self::json($this->fakeKnowledgeBankSummary($bank)),
            $method === 'DELETE' && $resource === '' => $this->removeFakeKnowledgeBank($bank),
            $method === 'POST' && $resource === 'ingest' => $this->ingestFakeKnowledge($bank, $body),
            $method === 'POST' && $resource === 'search' => $this->searchFakeKnowledge($bank, $body),
            $method === 'GET' && $resource === 'documents' && $id === '' => $this->listFakeKnowledgeDocuments($bank, Query::parse($query)),
            $method === 'GET' && $resource === 'documents' => $this->getFakeKnowledgeDocument($bank, $id),
            $method === 'DELETE' && $resource === 'documents' && $id !== '' => $this->removeFakeKnowledgeDocument($bank, $id),
            $method === 'GET' && $resource === 'operations' => $this->fakeKnowledgeOperation($bank, $id),
            default => null,
        };
    }

    private static function knowledgeBankPath(string $bank): string
    {
        return self::KNOWLEDGE_BANKS.'/'.rawurlencode($bank);
    }

    /** @param array<string, mixed> $body */
    private function createFakeKnowledgeBank(array $body): ResponseInterface
    {
        $bank = $body['bank_id'] ?? null;
        if (! is_string($bank)) {
            return self::json(['detail' => [self::error(['body', 'bank_id'], 'string_type', 'Expected a bank id', $bank)]], 422);
        }
        $bank = trim($bank);
        if ($bank === '') {
            return self::json(['detail' => 'Bank id must not be empty'], 400);
        }
        if (isset($this->memories[$bank])) {
            return self::json(['detail' => "'{$bank}' is already a memory bank"], 409);
        }

        $this->knowledgeBanks[$bank] ??= ['created' => self::knowledgeTime(), 'documents' => [], 'operations' => []];

        return self::json($this->fakeKnowledgeBankSummary($bank));
    }

    /** @return array<string, mixed> */
    private function fakeKnowledgeBankSummary(string $bank): array
    {
        $documents = $this->knowledgeBanks[$bank]['documents'];
        $count = count($documents);

        return [
            'bank_id' => $bank, 'created_at' => $this->knowledgeBanks[$bank]['created'],
            'document_count' => $count, 'passage_count' => $count,
            'ready_count' => $count, 'pending_count' => 0, 'failed_count' => 0,
            'documents_by_media_type' => (object) ($count === 0 ? [] : ['text' => $count]),
            'last_document_at' => $documents === [] ? null : max(array_column($documents, 'updated_at')),
        ];
    }

    /** @param array<string, mixed> $query */
    private function listFakeKnowledgeBanks(array $query): ResponseInterface
    {
        [$limit, $offset] = self::knowledgePage($query, default: 100, minimum: 0, maximum: 1000);
        if ($limit === false || $offset === false) {
            return self::invalidKnowledgePage($query, $limit);
        }
        $term = is_string($query['q'] ?? null) ? $query['q'] : '';
        $ids = array_values(array_filter(array_keys($this->knowledgeBanks), static fn (string|int $bank): bool => self::knowledgeContains((string) $bank, $term)));
        usort($ids, fn (string|int $a, string|int $b): int => strcmp($this->knowledgeBanks[$b]['created'], $this->knowledgeBanks[$a]['created'])
            ?: strcmp((string) $a, (string) $b));
        $banks = array_map(fn (string|int $bank): array => $this->fakeKnowledgeBankSummary((string) $bank), array_slice($ids, $offset, $limit));

        return self::json(['banks' => $banks, 'total' => count($ids), 'limit' => $limit, 'offset' => $offset]);
    }

    private function removeFakeKnowledgeBank(string $bank): ResponseInterface
    {
        unset($this->knowledgeBanks[$bank]);

        return self::json(['deleted' => true]);
    }

    /** @param array<string, mixed> $body */
    private function ingestFakeKnowledge(string $bank, array $body): ResponseInterface
    {
        $items = $body['items'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || $items === []) {
            return self::json(['detail' => [self::error(['body', 'items'], 'value_error', 'Expected a non-empty list of documents', $items)]], 422);
        }
        $entries = [];
        foreach ($items as $i => $item) {
            if (! is_array($item) || ! is_string($item['text'] ?? null) || $item['text'] === '') {
                return self::json(['detail' => [self::error(['body', 'items', $i, 'text'], 'value_error', 'Expected non-empty text', $item)]], 422);
            }
            if (trim($item['text']) === '') {
                return self::json(['detail' => 'The file holds nothing to search'], 400);
            }
            if (($item['strategy'] ?? null) !== null) {
                throw new LogicException('HindsightFake does not run Knowledge Bank ingestion strategies. Stub the response with respondTo().');
            }
            $id = is_string($item['document_id'] ?? null) && $item['document_id'] !== '' ? $item['document_id'] : self::uuid();
            if (isset($entries[$id])) {
                return self::json(['detail' => "document '{$id}' appears more than once in this ingest"], 400);
            }
            $entries[$id] = [
                'id' => $id, 'text' => $item['text'],
                'filename' => is_string($item['filename'] ?? null) && $item['filename'] !== '' ? $item['filename'] : $id.'.md',
                'tags' => self::strings($item['tags'] ?? []),
            ];
        }

        $ids = $changed = $unchanged = $operations = [];
        $now = self::knowledgeTime();
        foreach ($entries as ['id' => $id, 'text' => $text, 'filename' => $filename, 'tags' => $tags]) {
            $existing = $this->knowledgeBanks[$bank]['documents'][$id] ?? null;
            $ids[] = $id;
            if ($existing !== null && $existing['text'] === $text && $existing['filename'] === $filename && self::tagsMatch($existing['tags'], $tags, 'exact')) {
                $unchanged[] = $id;
                continue;
            }
            $this->knowledgeBanks[$bank]['documents'][$id] = [
                'document_id' => $id, 'filename' => $filename, 'text' => $text, 'tags' => $tags,
                'created_at' => $existing['created_at'] ?? $now, 'updated_at' => $now,
            ];
            $changed[] = $id;
        }
        $async = ($body['async'] ?? false) === true;
        if ($async && $changed !== []) {
            $operations[] = $operation = self::uuid();
            $this->knowledgeBanks[$bank]['operations'][$operation] = ['documents' => $changed, 'time' => $now];
        }

        return self::json(['document_ids' => $ids, 'operation_ids' => $operations, 'unchanged_document_ids' => $unchanged], $async ? 202 : 200);
    }

    /** @param array<string, mixed> $body */
    private function searchFakeKnowledge(string $bank, array $body): ResponseInterface
    {
        $unsupported = array_diff(array_keys($body), ['query', 'tags', 'tags_match', 'document_ids', 'media_types', 'max_tokens', 'budget', 'enable_reranking', 'trace']);
        if ($unsupported !== [] || ($body['trace'] ?? false)) {
            throw new LogicException('HindsightFake supports text-only Knowledge Bank searches with tag, document and media-type filters. Stub extra behavior with respondTo().');
        }
        if (! is_string($body['query'] ?? null) || trim($body['query']) === '') {
            return self::json(['detail' => 'search needs a query, a query_image or a query_video'], 400);
        }

        $tags = self::strings($body['tags'] ?? []);
        $ids = self::strings($body['document_ids'] ?? []);
        $mediaTypes = self::strings($body['media_types'] ?? []);
        $match = is_string($body['tags_match'] ?? null) ? $body['tags_match'] : 'any';
        $documents = array_filter($this->knowledgeBanks[$bank]['documents'], static fn (array $document): bool => ($ids === [] || in_array($document['document_id'], $ids, true))
            && ($mediaTypes === [] || in_array('text', $mediaTypes, true))
            && self::tagsMatch($document['tags'], $tags, $match));
        $results = [];
        foreach ($documents as $document) {
            $details = self::fakeKnowledgeDocumentSummary($bank, $document);
            $results[] = [
                ...self::fakeKnowledgePassage($document['text']),
                ...array_intersect_key($details, array_flip(['document_id', 'filename', 'tags', 'document_url'])),
            ];
        }

        return self::json(['results' => $results, 'trace' => null]);
    }

    /** @param array<string, mixed> $query */
    private function listFakeKnowledgeDocuments(string $bank, array $query): ResponseInterface
    {
        [$limit, $offset] = self::knowledgePage($query, default: 50, minimum: 1, maximum: 500);
        if ($limit === false || $offset === false) {
            return self::invalidKnowledgePage($query, $limit);
        }
        $term = is_string($query['q'] ?? null) ? $query['q'] : '';
        $tags = self::strings((array) ($query['tags'] ?? []));
        $documents = [];
        if (($query['status'] ?? 'ready') === 'ready' && ($query['media_type'] ?? 'text') === 'text') {
            $documents = array_values(array_filter($this->knowledgeBanks[$bank]['documents'], static fn (array $document): bool => (
                self::knowledgeContains($document['document_id'], $term) || self::knowledgeContains($document['filename'], $term)
            ) && ($tags === [] || array_intersect($document['tags'], $tags) !== [])));
        }
        usort($documents, static fn (array $a, array $b): int => strcmp($b['updated_at'], $a['updated_at']) ?: strcmp($a['document_id'], $b['document_id']));
        $page = array_map(static fn (array $document): array => self::fakeKnowledgeDocumentSummary($bank, $document), array_slice($documents, $offset, $limit));

        return self::json(['documents' => $page, 'total' => count($documents)]);
    }

    private function getFakeKnowledgeDocument(string $bank, string $id): ResponseInterface
    {
        $document = $this->knowledgeBanks[$bank]['documents'][$id] ?? null;

        return $document === null
            ? self::json(['detail' => "document '{$id}' not found"], 404)
            : self::json(self::fakeKnowledgeDocumentSummary($bank, $document) + ['passages' => [self::fakeKnowledgePassage($document['text'])]]);
    }

    private function removeFakeKnowledgeDocument(string $bank, string $id): ResponseInterface
    {
        if (! isset($this->knowledgeBanks[$bank]['documents'][$id])) {
            return self::json(['detail' => "document '{$id}' not found"], 404);
        }
        unset($this->knowledgeBanks[$bank]['documents'][$id]);

        return self::json(['deleted' => true]);
    }

    private function fakeKnowledgeOperation(string $bank, string $id): ResponseInterface
    {
        $operation = $this->knowledgeBanks[$bank]['operations'][$id] ?? null;
        $type = $operation === null ? null : 'knowledge_ingest';

        return self::json([
            'id' => $id, 'operation_id' => $id, 'status' => $operation === null ? 'not_found' : 'completed',
            'operation_type' => $type, 'task_type' => $type,
            'created_at' => $operation['time'] ?? null, 'updated_at' => $operation['time'] ?? null, 'completed_at' => $operation['time'] ?? null,
            'result_metadata' => $operation === null ? null : ['document_ids' => $operation['documents'], 'num_sub_batches' => 1],
        ]);
    }

    /**
     * @param array{document_id: string, filename: string, text: string, tags: list<string>, created_at: string, updated_at: string} $document
     * @return array<string, mixed>
     */
    private static function fakeKnowledgeDocumentSummary(string $bank, array $document): array
    {
        return [
            ...array_diff_key($document, ['text' => true]),
            'content_type' => 'text/markdown', 'media_type' => 'text', 'size_bytes' => strlen($document['text']),
            'status' => 'ready', 'error' => null, 'passage_count' => 1,
            'document_url' => self::knowledgeBankPath($bank).'/documents/'.rawurlencode($document['document_id']).'/file',
            'source_document_id' => null,
        ];
    }

    /** @return array<string, mixed> */
    private static function fakeKnowledgePassage(string $text): array
    {
        return ['index' => 0, 'media_type' => 'text', 'text' => $text, 'page' => null, 'start_ms' => null, 'end_ms' => null, 'passage_url' => null];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{int|false, int|false}
     */
    private static function knowledgePage(array $query, int $default, int $minimum, int $maximum): array
    {
        $limit = filter_var($query['limit'] ?? $default, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return [$limit === false ? false : min($limit, $maximum), $offset];
    }

    /** @param array<string, mixed> $query */
    private static function invalidKnowledgePage(array $query, int|false $limit): ResponseInterface
    {
        $field = $limit === false ? 'limit' : 'offset';

        return self::json(['detail' => [self::error(['query', $field], 'value_error', 'Invalid page parameter', $query[$field] ?? null)]], 422);
    }

    private static function knowledgeContains(string $value, string $term): bool
    {
        return $term === '' || preg_match('/'.preg_quote($term, '/').'/iu', $value) === 1;
    }

    private static function knowledgeTime(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }
}
