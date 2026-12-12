<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight;

use Closure;
use DateTimeInterface;
use Fedoseev\Hindsight\Exceptions\ConfigurationException;
use Fedoseev\Hindsight\Exceptions\OperationFailedException;
use Fedoseev\Hindsight\Exceptions\TimeoutException;
use Fedoseev\Hindsight\Responses\Fields;
use Fedoseev\Hindsight\Responses\Operation;
use Fedoseev\Hindsight\Responses\OperationStatus;
use Fedoseev\Hindsight\Responses\RecallResponse;
use Fedoseev\Hindsight\Responses\ReflectResponse;
use Fedoseev\Hindsight\Responses\RetainResponse;
use Generator;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\MultipartStream;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use stdClass;

/**
 * Client for the Hindsight HTTP API.
 *
 * Method names and arguments follow the official Python and TypeScript clients. Endpoints without a
 * dedicated method are reachable through request(). Methods that return arrays return the decoded
 * JSON with the API's own snake_case keys.
 *
 * Not final only so that Testing\HindsightFake can stand in for it. Other subclasses are not supported:
 * withTimeout() returns a plain Hindsight client, which the middleware, the tools and the job call.
 *
 * @see https://hindsight.vectorize.io/api-reference
 */
class Hindsight
{
    public const VERSION = '0.3.0';

    private const KNOWLEDGE_BANKS_PATH = '/v1/default/knowledge-banks';

    /** How many memories the server reads by ID in one request. */
    private const MEMORIES_PER_REQUEST = 100;

    private readonly Transport $transport;

    /** Set when the client built its own Guzzle client, so withTimeout() can build another. */
    private readonly ?Closure $rebuild;

    /**
     * @param  string  $baseUrl  Where the API listens, e.g. http://localhost:8888 or https://api.hindsight.vectorize.io.
     * @param  string|null  $apiKey  Sent as a Bearer token. Not needed for a local server without auth.
     * @param  ClientInterface|null  $httpClient  Any PSR-18 client. Defaults to Guzzle with the given timeout.
     * @param  float  $timeout  Seconds to wait for a response when the default client is used. Synchronous retain and
     *                          reflect call an LLM on the server, so they take longer than a plain HTTP request.
     * @param  array<string, string>  $headers  Extra headers for every request.
     * @param  LoggerInterface|null  $logger  Receives a warning when the server ignored a parameter it does not know,
     *                                        e.g. a misspelled key in $options.
     *
     * @throws ConfigurationException when the URL is not an http(s) URL.
     */
    public function __construct(
        string $baseUrl = 'http://localhost:8888',
        ?string $apiKey = null,
        ?ClientInterface $httpClient = null,
        float $timeout = 120.0,
        array $headers = [],
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?LoggerInterface $logger = null,
    ) {
        $parts = parse_url($baseUrl);

        $valid = $parts !== false
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== ''
            // Underscores (Docker Compose service names) and Unicode hosts are fine; whitespace never is.
            && preg_match('/[\s\x00-\x1f\x7f]/', $parts['host']) !== 1;

        if (! $valid) {
            throw new ConfigurationException("The Hindsight URL must be an http or https URL, got '{$baseUrl}'.");
        }

        $factory = new HttpFactory;

        $this->rebuild = $httpClient === null
            ? static fn (float $seconds): self => new self($baseUrl, $apiKey, null, $seconds, $headers, $requestFactory, $streamFactory, $logger)
            : null;

        $this->transport = new Transport(
            $baseUrl,
            $apiKey,
            $httpClient ?? new GuzzleClient(['timeout' => $timeout, 'connect_timeout' => min(10.0, $timeout)]),
            $requestFactory ?? $factory,
            $streamFactory ?? $factory,
            $headers,
            $logger,
        );
    }

    /**
     * A copy of this client that gives up after $seconds, e.g. for calls on a user's request path.
     *
     * A client created with your own PSR-18 client is returned unchanged: its timeout is set on that client.
     */
    public function withTimeout(float $seconds): self
    {
        return $this->rebuild === null ? $this : ($this->rebuild)($seconds);
    }

    // Monitoring

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return $this->transport->json('GET', '/health');
    }

    /**
     * The server version and the features it has enabled.
     *
     * @return array<string, mixed>
     */
    public function version(): array
    {
        return $this->transport->json('GET', '/version');
    }

    // Memories

    /**
     * Store one memory. The server extracts facts from it with its LLM unless the bank or server runs without one.
     *
     * @param  string|list<array<string, mixed>>  $content  Text, or content blocks so images sit where they appear.
     * @param  DateTimeInterface|string|null  $timestamp  When it happened. Null means now; "unset" stores no time.
     * @param  array<string, string>|null  $metadata
     * @param  list<array{text: string, type?: string|null}>|null  $entities  Added to the entities the server extracts.
     * @param  list<string>|null  $tags  Used to scope recall and reflect, e.g. ["user:42"].
     * @param  string|null  $updateMode  For an existing document_id: "replace" (default) or "append".
     * @param  bool  $async  Return at once and process in the background; poll with waitForOperation().
     * @param  string|null  $operationId  Caller-chosen UUID that makes an async retry idempotent. Ignored when sync.
     * @param  array<string, mixed>  $options  Other item fields, e.g. ["observation_scopes" => "per_tag"].
     */
    public function retain(
        string $bankId,
        string|array $content,
        DateTimeInterface|string|null $timestamp = null,
        ?string $context = null,
        ?string $documentId = null,
        ?array $metadata = null,
        ?array $entities = null,
        ?array $tags = null,
        ?string $updateMode = null,
        bool $async = false,
        ?string $operationId = null,
        ?string $strategy = null,
        array $options = [],
    ): RetainResponse {
        $item = [
            'content' => $content,
            'timestamp' => $timestamp,
            'context' => $context,
            'metadata' => $metadata,
            'document_id' => $documentId,
            'entities' => $entities,
            'tags' => $tags,
            'strategy' => $strategy,
            'update_mode' => $updateMode,
        ];

        return $this->retainBatch($bankId, [[...array_filter($item, static fn (mixed $value): bool => $value !== null), ...$options]], $async, $operationId);
    }

    /**
     * Store several memories in one request.
     *
     * @param  list<array<string, mixed>>  $items  Each with "content" and any MemoryItem field. Keys may be
     *                                             snake_case as in the API or camelCase, e.g. "documentId".
     */
    public function retainBatch(string $bankId, array $items, bool $async = false, ?string $operationId = null): RetainResponse
    {
        $body = [
            'items' => array_map(self::memoryItem(...), array_values($items)),
            'async' => $async,
        ];

        // The API reads operation_id for async retains only, so a sync call never sends it.
        if ($async && $operationId !== null) {
            $body['operation_id'] = $operationId;
        }

        return RetainResponse::fromArray($this->transport->json('POST', Transport::path('/v1/default/banks/%s/memories', $bankId), $body));
    }

    /**
     * Find the memories most relevant to a query.
     *
     * @param  list<string>|null  $types  Any of "world", "experience" and "observation". Null means all.
     * @param  int  $maxTokens  Upper bound for the size of the returned memories.
     * @param  list<string>|null  $tags  Only memories with these tags, matched as $tagsMatch says.
     * @param  array<string, mixed>  $options  Other request fields, e.g. ["include" => ["chunks" => ["max_tokens" => 2000]]].
     */
    public function recall(
        string $bankId,
        string $query,
        ?array $types = null,
        Budget|string $budget = Budget::Mid,
        int $maxTokens = 4096,
        ?array $tags = null,
        TagsMatch|string $tagsMatch = TagsMatch::Any,
        DateTimeInterface|string|null $queryTimestamp = null,
        bool $trace = false,
        array $options = [],
    ): RecallResponse {
        $body = [
            'query' => $query,
            'budget' => Transport::value($budget),
            'max_tokens' => $maxTokens,
            'types' => $types,
            'tags' => $tags,
            'tags_match' => self::tagsMatch($tagsMatch),
            'query_timestamp' => Transport::value($queryTimestamp),
            'trace' => $trace ?: null,
        ];

        return RecallResponse::fromArray($this->transport->json(
            'POST',
            Transport::path('/v1/default/banks/%s/memories/recall', $bankId),
            [...self::withoutNulls($body), ...$options],
        ));
    }

    /**
     * Answer a question by reasoning over the bank's memories, mental models and directives with the server's LLM.
     *
     * @param  array<string, mixed>|null  $responseSchema  JSON Schema for a structured answer in $structuredOutput.
     * @param  list<string>|null  $tags
     * @param  bool  $includeFacts  Return the memories the answer is based on in $basedOn.
     * @param  array<string, mixed>  $options  Other request fields, e.g. ["fact_types" => ["world"]].
     */
    public function reflect(
        string $bankId,
        string $query,
        Budget|string $budget = Budget::Low,
        ?int $maxTokens = null,
        ?array $responseSchema = null,
        ?array $tags = null,
        TagsMatch|string $tagsMatch = TagsMatch::Any,
        bool $includeFacts = false,
        array $options = [],
    ): ReflectResponse {
        $body = [
            'query' => $query,
            'budget' => Transport::value($budget),
            'max_tokens' => $maxTokens,
            'response_schema' => $responseSchema,
            'tags' => $tags,
            'tags_match' => self::tagsMatch($tagsMatch),
            'include' => $includeFacts ? ['facts' => new stdClass] : null,
        ];

        return ReflectResponse::fromArray($this->transport->json(
            'POST',
            Transport::path('/v1/default/banks/%s/reflect', $bankId),
            [...self::withoutNulls($body), ...$options],
        ));
    }

    /**
     * Page through stored memories.
     *
     * @param  list<string>|null  $tags
     * @param  array<string, mixed>  $query  Other query parameters, e.g. ["document_id" => "doc-1"].
     * @return array<string, mixed>
     */
    public function listMemories(
        string $bankId,
        ?string $type = null,
        ?string $search = null,
        ?array $tags = null,
        ?int $limit = null,
        ?int $offset = null,
        array $query = [],
    ): array {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/memories/list', $bankId), query: [
            'type' => $type, 'q' => $search, 'tags' => $tags, 'limit' => $limit, 'offset' => $offset, ...$query,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMemory(string $bankId, string $memoryId): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/memories/%s', $bankId, $memoryId));
    }

    /**
     * Read several memories by ID, e.g. to check that recalled facts still stand before quoting them (Hindsight 1.3.2+).
     *
     * A memory that was deleted, or that the caller may not read, is listed in missing. An invalidated one is still
     * returned, with its state set to "invalidated". The server takes 100 IDs at a time; more are sent in several requests.
     *
     * @param  array<array-key, string>  $memoryIds
     * @return array{items: array<string, array<string, mixed>>, missing: list<string>}  Memories by ID, with the fields of getMemory().
     */
    public function getMemories(string $bankId, array $memoryIds): array
    {
        $memories = ['items' => [], 'missing' => []];

        foreach (array_chunk(array_values(array_unique($memoryIds)), self::MEMORIES_PER_REQUEST) as $ids) {
            $response = $this->transport->json('POST', Transport::path('/v1/default/banks/%s/memories/get', $bankId), ['ids' => $ids]);

            foreach (Fields::map($response, 'items') ?? [] as $id => $memory) {
                $memories['items'][$id] = Fields::map([$memory], '0') ?? [];
            }

            $memories['missing'] = [...$memories['missing'], ...Fields::strings($response, 'missing')];
        }

        return $memories;
    }

    /**
     * Delete every memory in the bank, or only those of one type. The bank itself stays.
     *
     * @return array<string, mixed>
     */
    public function clearMemories(string $bankId, ?string $type = null): array
    {
        return $this->transport->json('DELETE', Transport::path('/v1/default/banks/%s/memories', $bankId), query: ['type' => $type]);
    }

    // Banks

    /**
     * @return array<string, mixed>
     */
    public function listBanks(?string $search = null, ?int $limit = null, ?int $offset = null): array
    {
        return $this->transport->json('GET', '/v1/default/banks', query: ['q' => $search, 'limit' => $limit, 'offset' => $offset]);
    }

    /**
     * Create a bank, or update it if it exists. Retain also creates a missing bank, with default settings.
     *
     * @param  string|null  $name  A display label shown in listBanks().
     * @param  string|null  $reflectMission  How reflect should interpret and use the bank's memories.
     * @param  array<string, mixed>  $options  Other fields, e.g. ["disposition_empathy" => 4, "enable_observations" => false].
     * @return array<string, mixed>
     */
    public function createBank(string $bankId, ?string $name = null, ?string $reflectMission = null, array $options = []): array
    {
        return $this->transport->json('PUT', Transport::path('/v1/default/banks/%s', $bankId), [
            ...self::withoutNulls(['name' => $name, 'reflect_mission' => $reflectMission]),
            ...$options,
        ]);
    }

    /**
     * Change only the given fields of a bank.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function updateBank(string $bankId, ?string $name = null, ?string $reflectMission = null, array $options = []): array
    {
        return $this->transport->json('PATCH', Transport::path('/v1/default/banks/%s', $bankId), [
            ...self::withoutNulls(['name' => $name, 'reflect_mission' => $reflectMission]),
            ...$options,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getBankStats(string $bankId): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/stats', $bankId));
    }

    /**
     * What the bank learned between two dates: memories per hour, new documents, the entities mentioned most and the
     * observation with the most evidence (Hindsight 1.3.1+).
     *
     * @param  DateTimeInterface|string  $from  Inclusive.
     * @param  DateTimeInterface|string  $until  Exclusive.
     * @return array<string, mixed>
     */
    public function getBankStatsSummary(string $bankId, DateTimeInterface|string $from, DateTimeInterface|string $until): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/stats/summary', $bankId), query: [
            'start_date' => $from, 'end_date' => $until,
        ]);
    }

    /**
     * Delete the bank with all its memories, documents, mental models and directives.
     *
     * @return array<string, mixed>
     */
    public function deleteBank(string $bankId): array
    {
        return $this->transport->json('DELETE', Transport::path('/v1/default/banks/%s', $bankId));
    }

    /**
     * The extra ids that also reach this bank, the primary one first.
     *
     * @return array<string, mixed>
     */
    public function listBankAliases(string $bankId): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/aliases', $bankId));
    }

    /**
     * Make $alias reach this bank too, for example to rename a bank without moving every
     * client at once. A primary alias is also the id the bank is shown as.
     *
     * @return array<string, mixed>
     */
    public function addBankAlias(string $bankId, string $alias, bool $primary = false): array
    {
        $body = ['alias' => $alias];

        if ($primary) {
            $body['primary'] = true;
        }

        return $this->transport->json('POST', Transport::path('/v1/default/banks/%s/aliases', $bankId), $body);
    }

    /**
     * Show the bank under $alias, or with $primary false go back to its own id.
     *
     * @return array<string, mixed>
     */
    public function setPrimaryBankAlias(string $bankId, string $alias, bool $primary = true): array
    {
        return $this->transport->json('PATCH', Transport::path('/v1/default/banks/%s/aliases/%s', $bankId, $alias), [
            'primary' => $primary,
        ]);
    }

    /**
     * Stop $alias from reaching this bank. The bank and its memories stay.
     *
     * @return array<string, mixed>
     */
    public function removeBankAlias(string $bankId, string $alias): array
    {
        return $this->transport->json('DELETE', Transport::path('/v1/default/banks/%s/aliases/%s', $bankId, $alias));
    }

    /**
     * The bank's effective configuration and the fields it overrides.
     *
     * @return array<string, mixed>
     */
    public function getBankConfig(string $bankId): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/config', $bankId));
    }

    /**
     * @param  array<string, mixed>  $updates  Configuration fields, e.g. ["retain_chunk_size" => 2000].
     * @return array<string, mixed>
     */
    public function updateBankConfig(string $bankId, array $updates): array
    {
        return $this->transport->json('PATCH', Transport::path('/v1/default/banks/%s/config', $bankId), ['updates' => (object) $updates]);
    }

    /**
     * Remove the bank's overrides so it uses the server defaults again.
     *
     * @return array<string, mixed>
     */
    public function resetBankConfig(string $bankId): array
    {
        return $this->transport->json('DELETE', Transport::path('/v1/default/banks/%s/config', $bankId));
    }

    // Documents

    /**
     * @param  list<string>|null  $tags
     * @param  string|null  $cursor  The next_cursor of the previous page, instead of an offset (Hindsight 1.3.2+).
     * @param  array<string, mixed>  $query  Other query parameters, e.g. ["tags_match" => TagsMatch::AllStrict].
     * @return array<string, mixed>
     */
    public function listDocuments(
        string $bankId,
        ?string $search = null,
        ?array $tags = null,
        ?int $limit = null,
        ?int $offset = null,
        ?string $cursor = null,
        array $query = [],
    ): array {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/documents', $bankId), query: [
            'q' => $search, 'tags' => $tags, 'limit' => $limit, 'offset' => $offset, 'cursor' => $cursor, ...$query,
        ]);
    }

    /**
     * Every document of the bank, newest first, fetched page by page while you iterate.
     *
     * The order is by creation, which a later retain into the same document does not change, so the loop may update
     * documents. If it deletes them, collect the IDs first: only Hindsight 1.3.2+ on PostgreSQL resumes after the last
     * document it returned. Other servers count how many they returned, and a deletion makes them skip one.
     *
     * @param  list<string>|null  $tags
     * @param  array<string, mixed>  $query  Other filters, as in listDocuments().
     * @return Generator<int, array<string, mixed>>
     */
    public function eachDocument(string $bankId, ?string $search = null, ?array $tags = null, int $pageSize = 100, array $query = []): Generator
    {
        $cursor = null;
        $seen = 0;

        do {
            $page = $this->listDocuments($bankId, $search, $tags, $pageSize, $cursor === null && $seen > 0 ? $seen : null, $cursor, [
                'time_field' => 'created_at', ...$query,
            ]);
            $documents = Fields::objects($page, 'items');

            foreach ($documents as $document) {
                yield $seen++ => $document;
            }

            $hadCursor = $cursor !== null;
            $cursor = Fields::string($page, 'next_cursor');

            // Without a cursor this is the last page, or a server older than 1.3.2, where the total says whether
            // more follow. A capped search reports too low a total: there only a page that is not full is the last.
            $more = $cursor !== null || (! $hadCursor && (Fields::bool($page, 'total_is_estimate') === true
                ? count($documents) >= (Fields::int($page, 'limit') ?? $pageSize)
                : $seen < (Fields::int($page, 'total') ?? 0)));
        } while ($documents !== [] && $more);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDocument(string $bankId, string $documentId): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/documents/%s', $bankId, $documentId));
    }

    /**
     * Delete a document and the memories extracted from it.
     *
     * @return array<string, mixed>
     */
    public function deleteDocument(string $bankId, string $documentId): array
    {
        return $this->transport->json('DELETE', Transport::path('/v1/default/banks/%s/documents/%s', $bankId, $documentId));
    }

    // Knowledge banks (Hindsight 1.3+)

    /** @return array<string, mixed> */
    public function createKnowledgeBank(string $bankId): array
    {
        return $this->transport->json('POST', self::KNOWLEDGE_BANKS_PATH, ['bank_id' => $bankId]);
    }

    /** @return array<string, mixed> */
    public function listKnowledgeBanks(?string $search = null, ?int $limit = null, ?int $offset = null): array
    {
        return $this->transport->json('GET', self::KNOWLEDGE_BANKS_PATH, query: ['q' => $search, 'limit' => $limit, 'offset' => $offset]);
    }

    /** @return array<string, mixed> */
    public function getKnowledgeBank(string $bankId): array
    {
        return $this->transport->json('GET', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s', $bankId));
    }

    /** @return array<string, mixed> */
    public function deleteKnowledgeBank(string $bankId): array
    {
        return $this->transport->json('DELETE', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s', $bankId));
    }

    /**
     * Upload local files for background indexing. Every path becomes one document.
     *
     * @param  list<array{path: string, filename?: string|null, document_id?: string|null, tags?: list<string>, strategy?: string|null}>  $files
     * @return array<string, mixed> Contains document_ids, operation_ids and unchanged_document_ids.
     */
    public function ingestKnowledgeFiles(string $bankId, #[SensitiveParameter] array $files): array
    {
        if ($files === [] || ! array_is_list($files)) {
            throw new InvalidArgumentException('Supply a non-empty list of knowledge files.');
        }

        $parts = [];
        $body = null;
        try {
            $options = [];
            $hasOptions = false;
            foreach ($files as $index => $file) {
                $path = $file['path'];
                $filename = $file['filename'] ?? basename($path);
                if ($filename === '' || strpbrk($filename, "\"\\/\r\n\0") !== false) {
                    throw new InvalidArgumentException("Knowledge file {$index} needs a filename without path separators, quotes or line breaks.");
                }

                $stream = is_file($path) ? @fopen($path, 'rb') : false;
                if ($stream === false) {
                    throw new InvalidArgumentException("Knowledge file {$index} must be a readable local file.");
                }
                $parts[] = ['name' => 'files', 'filename' => $filename, 'contents' => $stream];

                $option = self::withoutNulls([
                    'document_id' => $file['document_id'] ?? null,
                    'tags' => $file['tags'] ?? null,
                    'strategy' => $file['strategy'] ?? null,
                ]);
                $hasOptions = $hasOptions || $option !== [];
                $options[] = (object) $option;
            }

            if ($hasOptions) {
                $parts[] = ['name' => 'request', 'contents' => json_encode(['files' => $options], JSON_THROW_ON_ERROR)];
            }

            $body = new MultipartStream($parts);

            return $this->transport->json('POST', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s/files/ingest', $bankId), $body);
        } finally {
            $body?->close();
            // Preparation can fail before the multipart stream takes ownership of every file.
            foreach ($parts as $part) {
                if (is_resource($part['contents'])) {
                    fclose($part['contents']);
                }
            }
        }
    }

    /**
     * Index Markdown text. A stable document_id replaces the earlier revision of that document.
     *
     * @param  list<array{text: string, document_id?: string|null, filename?: string|null, tags?: list<string>, strategy?: string|null}>  $items
     * @return array<string, mixed> Contains document_ids, operation_ids and unchanged_document_ids.
     */
    public function ingestKnowledgeTexts(string $bankId, array $items, bool $async = false): array
    {
        return $this->transport->json('POST', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s/ingest', $bankId), [
            'items' => $items,
            'async' => $async,
        ]);
    }

    /**
     * Search the passages of source documents.
     *
     * @param  list<string>|null  $tags
     * @param  list<string>|null  $documentIds
     * @param  array<string, mixed>  $options  Other search parameters, such as trace or enable_reranking.
     * @return array<string, mixed>
     */
    public function searchKnowledgeBank(
        string $bankId,
        ?string $query = null,
        ?int $maxTokens = null,
        ?array $tags = null,
        TagsMatch|string $tagsMatch = TagsMatch::Any,
        ?array $documentIds = null,
        array $options = [],
    ): array {
        return $this->transport->json('POST', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s/search', $bankId), [
            ...self::withoutNulls([
                'query' => $query, 'max_tokens' => $maxTokens, 'tags' => $tags,
                'tags_match' => self::tagsMatch($tagsMatch), 'document_ids' => $documentIds,
            ]),
            ...$options,
        ]);
    }

    /**
     * @param  list<string>|null  $tags
     * @return array<string, mixed>
     */
    public function listKnowledgeDocuments(
        string $bankId,
        ?string $search = null,
        ?string $status = null,
        ?string $mediaType = null,
        ?array $tags = null,
        ?int $limit = null,
        ?int $offset = null,
    ): array {
        return $this->transport->json('GET', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s/documents', $bankId), query: [
            'q' => $search, 'status' => $status, 'media_type' => $mediaType, 'tags' => $tags, 'limit' => $limit, 'offset' => $offset,
        ]);
    }

    /** @return array<string, mixed> */
    public function getKnowledgeDocument(string $bankId, string $documentId): array
    {
        return $this->transport->json('GET', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s/documents/%s', $bankId, $documentId));
    }

    /** Download the original stored file. The caller owns the response body stream. */
    public function downloadKnowledgeDocument(string $bankId, string $documentId): ResponseInterface
    {
        return $this->transport->getStream(Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s/documents/%s/file', $bankId, $documentId));
    }

    /**
     * Save a verified original file, replacing the destination after the whole stream matches.
     *
     * @param  string  $expectedSha256  A digest of the approved file from a trusted source.
     *
     * @throws Exceptions\DocumentDownloadException if the file could not be verified or saved.
     */
    public function downloadKnowledgeDocumentToFile(string $bankId, string $documentId, string $destination, string $expectedSha256): void
    {
        VerifiedDownload::save($destination, $expectedSha256, fn (): ResponseInterface => $this->downloadKnowledgeDocument($bankId, $documentId));
    }

    /** @return array<string, mixed> */
    public function deleteKnowledgeDocument(string $bankId, string $documentId): array
    {
        return $this->transport->json('DELETE', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s/documents/%s', $bankId, $documentId));
    }

    public function getKnowledgeBankOperation(string $bankId, string $operationId): Operation
    {
        return Operation::fromArray($this->transport->json('GET', Transport::path(self::KNOWLEDGE_BANKS_PATH.'/%s/operations/%s', $bankId, $operationId)));
    }

    /**
     * Wait for an async knowledge ingest to complete.
     *
     * @throws OperationFailedException when it fails, is cancelled or is unknown to the server.
     * @throws TimeoutException when it is still running after $timeout seconds.
     */
    public function waitForKnowledgeBankOperation(string $bankId, string $operationId, float $timeout = 60.0, float $interval = 0.5): Operation
    {
        return self::pollOperation(fn (): Operation => $this->getKnowledgeBankOperation($bankId, $operationId), $timeout, $interval);
    }

    // Directives

    /**
     * Add a rule that reflect always follows for this bank.
     *
     * @param  list<string>  $tags
     * @return array<string, mixed>
     */
    public function createDirective(string $bankId, string $name, string $content, int $priority = 0, bool $isActive = true, array $tags = []): array
    {
        return $this->transport->json('POST', Transport::path('/v1/default/banks/%s/directives', $bankId), [
            'name' => $name, 'content' => $content, 'priority' => $priority, 'is_active' => $isActive, 'tags' => $tags,
        ]);
    }

    /**
     * @param  list<string>|null  $tags
     * @return array<string, mixed>
     */
    public function listDirectives(string $bankId, ?array $tags = null, ?bool $activeOnly = null, ?int $limit = null, ?int $offset = null): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/directives', $bankId), query: [
            'tags' => $tags, 'active_only' => $activeOnly, 'limit' => $limit, 'offset' => $offset,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDirective(string $bankId, string $directiveId): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/directives/%s', $bankId, $directiveId));
    }

    /**
     * @param  array<string, mixed>  $changes  Any of name, content, priority, is_active and tags.
     * @return array<string, mixed>
     */
    public function updateDirective(string $bankId, string $directiveId, array $changes): array
    {
        return $this->transport->json('PATCH', Transport::path('/v1/default/banks/%s/directives/%s', $bankId, $directiveId), $changes);
    }

    public function deleteDirective(string $bankId, string $directiveId): mixed
    {
        return $this->transport->send('DELETE', Transport::path('/v1/default/banks/%s/directives/%s', $bankId, $directiveId));
    }

    // Mental models

    /**
     * Create a summary that the server keeps up to date as new memories arrive. Built in the background.
     *
     * @param  list<string>  $tags
     * @param  array<string, mixed>  $options  Other fields, e.g. ["trigger" => [...]].
     * @return array<string, mixed>  Contains mental_model_id and the operation_id of the first build.
     */
    public function createMentalModel(
        string $bankId,
        string $name,
        string $sourceQuery,
        ?string $id = null,
        array $tags = [],
        ?int $maxTokens = null,
        array $options = [],
    ): array {
        return $this->transport->json('POST', Transport::path('/v1/default/banks/%s/mental-models', $bankId), [
            ...self::withoutNulls([
                'name' => $name,
                'source_query' => $sourceQuery,
                'id' => $id,
                'tags' => $tags === [] ? null : $tags,
                'max_tokens' => $maxTokens,
            ]),
            ...$options,
        ]);
    }

    /**
     * @param  list<string>|null  $tags
     * @param  string|null  $detail  "metadata", "content" or "full".
     * @return array<string, mixed>
     */
    public function listMentalModels(string $bankId, ?array $tags = null, ?string $detail = null, ?int $limit = null, ?int $offset = null): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/mental-models', $bankId), query: [
            'tags' => $tags, 'detail' => $detail, 'limit' => $limit, 'offset' => $offset,
        ]);
    }

    /**
     * Full-text and vector search over the bank's mental models, pages included (Hindsight 1.3.2+).
     *
     * @param  int|null  $limit  At most 50. The server returns 10 by default.
     * @param  list<string>|null  $tags  Only mental models with these tags, matched as $tagsMatch says.
     * @return array<string, mixed>  Contains results, each with id, name, snippet and score, and total.
     */
    public function searchMentalModels(
        string $bankId,
        string $query,
        ?int $limit = null,
        ?array $tags = null,
        TagsMatch|string $tagsMatch = TagsMatch::Any,
    ): array {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/mental-models/search', $bankId), query: [
            'q' => $query, 'limit' => $limit, 'tags' => $tags, 'tags_match' => self::tagsMatch($tagsMatch),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMentalModel(string $bankId, string $mentalModelId, ?string $detail = null): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/mental-models/%s', $bankId, $mentalModelId), query: ['detail' => $detail]);
    }

    /**
     * @param  array<string, mixed>  $changes  Any of name, source_query, max_tokens, tags and trigger.
     * @return array<string, mixed>
     */
    public function updateMentalModel(string $bankId, string $mentalModelId, array $changes): array
    {
        return $this->transport->json('PATCH', Transport::path('/v1/default/banks/%s/mental-models/%s', $bankId, $mentalModelId), $changes);
    }

    public function deleteMentalModel(string $bankId, string $mentalModelId): mixed
    {
        return $this->transport->send('DELETE', Transport::path('/v1/default/banks/%s/mental-models/%s', $bankId, $mentalModelId));
    }

    /**
     * Rebuild a mental model in the background.
     *
     * @return array<string, mixed>  Contains the operation_id to wait for.
     */
    public function refreshMentalModel(string $bankId, string $mentalModelId): array
    {
        return $this->transport->json('POST', Transport::path('/v1/default/banks/%s/mental-models/%s/refresh', $bankId, $mentalModelId));
    }

    // Pages (Hindsight 1.2.1 and later)

    /**
     * The bank's pages as a tree of folders and pages.
     *
     * @param  list<string>|null  $tags  Only pages with these tags, matched as $tagsMatch says.
     * @return array<string, mixed>  Contains roots, a list of nodes with their children.
     */
    public function getPageTree(string $bankId, ?array $tags = null, TagsMatch|string $tagsMatch = TagsMatch::Any): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/pages/tree', $bankId), query: [
            'tags' => $tags, 'tags_match' => self::tagsMatch($tagsMatch),
        ]);
    }

    /**
     * Create a page: a mental model in the page tree that the server writes in the background.
     *
     * @param  string|null  $parentId  The folder to put the page in. Null puts it at the root.
     * @param  list<string>  $tags
     * @param  array<string, mixed>  $options  Other fields, e.g. ["trigger" => [...]].
     * @return array<string, mixed>  Contains page_id, mental_model_id and the operation_id of the first build.
     */
    public function createPage(
        string $bankId,
        string $name,
        string $sourceQuery,
        ?string $parentId = null,
        array $tags = [],
        ?int $maxTokens = null,
        array $options = [],
    ): array {
        return $this->transport->json('POST', Transport::path('/v1/default/banks/%s/pages', $bankId), [
            ...self::withoutNulls([
                'name' => $name,
                'source_query' => $sourceQuery,
                'parent_id' => $parentId,
                'tags' => $tags === [] ? null : $tags,
                'max_tokens' => $maxTokens,
            ]),
            ...$options,
        ]);
    }

    /**
     * @param  string|null  $parentId  The folder to create it in. Null creates it at the root.
     * @return array<string, mixed>  The new folder node.
     */
    public function createPageFolder(string $bankId, string $name, ?string $parentId = null): array
    {
        return $this->transport->json('POST', Transport::path('/v1/default/banks/%s/pages/folders', $bankId), self::withoutNulls([
            'name' => $name,
            'parent_id' => $parentId,
        ]));
    }

    /**
     * A page as a markdown document with frontmatter.
     *
     * @return array<string, mixed>  Contains markdown, and name, body, tags and timestamp.
     */
    public function getPage(string $bankId, string $pageId): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/pages/%s', $bankId, $pageId));
    }

    /**
     * Full-text and vector search over the bank's pages.
     *
     * @param  int|null  $limit  At most 50. The server returns 10 by default.
     * @param  list<string>|null  $tags  Only pages with these tags, matched as $tagsMatch says.
     * @return array<string, mixed>  Contains results, each with id, name and snippet, and total.
     */
    public function searchPages(
        string $bankId,
        string $query,
        ?int $limit = null,
        ?array $tags = null,
        TagsMatch|string $tagsMatch = TagsMatch::Any,
    ): array {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/pages/search', $bankId), query: [
            'q' => $query, 'limit' => $limit, 'tags' => $tags, 'tags_match' => self::tagsMatch($tagsMatch),
        ]);
    }

    /**
     * All pages as markdown files: an index.md, one file per page and history logs.
     *
     * @return array<string, mixed>  Contains files, a list of path and content.
     */
    public function exportPages(string $bankId): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/pages/export', $bankId));
    }

    /**
     * Rename or move a folder or page, or change a page's options. A new source_query rebuilds the page in the background.
     *
     * @param  array<string, mixed>  $changes  Any of name, parent_id (null moves the node to the root), source_query, tags, max_tokens and trigger.
     * @return array<string, mixed>  The updated node.
     */
    public function updatePageNode(string $bankId, string $nodeId, array $changes): array
    {
        return $this->transport->json('PATCH', Transport::path('/v1/default/banks/%s/pages/nodes/%s', $bankId, $nodeId), $changes);
    }

    /**
     * Delete a folder or page with everything under it, including the mental models of its pages.
     */
    public function deletePageNode(string $bankId, string $nodeId): mixed
    {
        return $this->transport->send('DELETE', Transport::path('/v1/default/banks/%s/pages/nodes/%s', $bankId, $nodeId));
    }

    // Operations

    public function getOperation(string $bankId, string $operationId): Operation
    {
        return Operation::fromArray($this->transport->json('GET', Transport::path('/v1/default/banks/%s/operations/%s', $bankId, $operationId)));
    }

    /**
     * @param  string|null  $status  e.g. "pending", "processing", "completed" or "failed".
     * @return array<string, mixed>
     */
    public function listOperations(string $bankId, ?string $status = null, ?int $limit = null, ?int $offset = null): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/operations', $bankId), query: [
            'status' => $status, 'limit' => $limit, 'offset' => $offset,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelOperation(string $bankId, string $operationId): array
    {
        return $this->transport->json('DELETE', Transport::path('/v1/default/banks/%s/operations/%s', $bankId, $operationId));
    }

    /**
     * Queue a failed or cancelled operation again, or run a deferred one now.
     *
     * @return array<string, mixed>
     */
    public function retryOperation(string $bankId, string $operationId): array
    {
        return $this->transport->json('POST', Transport::path('/v1/default/banks/%s/operations/%s/retry', $bankId, $operationId));
    }

    /**
     * Poll an operation until it completes.
     *
     * @throws OperationFailedException when it fails, is cancelled or is unknown to the server.
     * @throws TimeoutException when it is still running after $timeout seconds.
     */
    public function waitForOperation(string $bankId, string $operationId, float $timeout = 60.0, float $interval = 0.5): Operation
    {
        return self::pollOperation(fn (): Operation => $this->getOperation($bankId, $operationId), $timeout, $interval);
    }

    /** @param Closure(): Operation $fetch */
    private static function pollOperation(Closure $fetch, float $timeout, float $interval): Operation
    {
        $deadline = microtime(true) + $timeout;

        while (true) {
            $operation = $fetch();

            if ($operation->status === OperationStatus::Completed) {
                return $operation;
            }

            if ($operation->isFinished()) {
                throw new OperationFailedException($operation);
            }

            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                throw new TimeoutException($operation, $timeout);
            }

            usleep((int) (min($interval, $remaining) * 1_000_000));
        }
    }

    // Webhooks

    /**
     * @param  list<string>|null  $eventTypes  The events to deliver. Null uses the server default.
     * @param  array<string, mixed>|null  $httpConfig  Delivery method, timeout_seconds, headers and params.
     * @return array<string, mixed>
     */
    public function createWebhook(
        string $bankId,
        string $url,
        #[SensitiveParameter] ?string $secret = null,
        ?array $eventTypes = null,
        ?bool $enabled = null,
        #[SensitiveParameter] ?array $httpConfig = null,
    ): array {
        return $this->transport->json('POST', Transport::path('/v1/default/banks/%s/webhooks', $bankId), self::withoutNulls([
            'url' => $url,
            'secret' => $secret,
            'event_types' => $eventTypes,
            'enabled' => $enabled,
            'http_config' => $httpConfig === null ? null : self::webhookHttpConfig($httpConfig),
        ]));
    }

    /** @return array<string, mixed> */
    public function listWebhooks(string $bankId, ?int $limit = null, ?int $offset = null): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/webhooks', $bankId), query: [
            'limit' => $limit, 'offset' => $offset,
        ]);
    }

    /**
     * @param  array<string, mixed>  $changes  Keys as in the API. Set secret to null to clear it.
     * @return array<string, mixed>
     */
    public function updateWebhook(string $bankId, string $webhookId, #[SensitiveParameter] array $changes): array
    {
        if (is_array($changes['http_config'] ?? null)) {
            $changes['http_config'] = self::webhookHttpConfig($changes['http_config']);
        }

        return $this->transport->json('PATCH', Transport::path('/v1/default/banks/%s/webhooks/%s', $bankId, $webhookId), $changes);
    }

    /** @return array<string, mixed> */
    public function deleteWebhook(string $bankId, string $webhookId): array
    {
        return $this->transport->json('DELETE', Transport::path('/v1/default/banks/%s/webhooks/%s', $bankId, $webhookId));
    }

    /** @return array<string, mixed> */
    public function listWebhookDeliveries(string $bankId, string $webhookId, ?int $limit = null, ?string $cursor = null): array
    {
        return $this->transport->json('GET', Transport::path('/v1/default/banks/%s/webhooks/%s/deliveries', $bankId, $webhookId), query: [
            'limit' => $limit, 'cursor' => $cursor,
        ]);
    }

    /** @param array<array-key, mixed> $config */
    private static function webhookHttpConfig(#[SensitiveParameter] array $config): object
    {
        foreach (['headers', 'params'] as $key) {
            if (is_array($config[$key] ?? null)) {
                $config[$key] = (object) $config[$key];
            }
        }

        return (object) $config;
    }

    // Anything else

    /**
     * Call any endpoint, e.g. request('GET', '/v1/default/banks/my-bank/tags').
     *
     * @param  array<array-key, mixed>|object|null  $body
     * @param  array<string, mixed>  $query
     * @return mixed  The decoded JSON, the raw text for a non-JSON body, or null for an empty one.
     */
    public function request(string $method, string $path, array|object|null $body = null, array $query = []): mixed
    {
        return $this->transport->send(strtoupper($method), '/'.ltrim($path, '/'), $body, $query);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function memoryItem(array $item): array
    {
        $normalized = [];

        foreach ($item as $key => $value) {
            $key = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', (string) $key));

            $normalized[$key] = match ($key) {
                'timestamp' => Transport::value($value),
                'metadata' => is_array($value) ? (object) $value : $value,
                default => $value,
            };
        }

        return $normalized;
    }

    private static function tagsMatch(TagsMatch|string $tagsMatch): ?string
    {
        $value = $tagsMatch instanceof TagsMatch ? $tagsMatch->value : $tagsMatch;

        // Leave the API default implicit so the request stays as small as the caller's intent.
        return $value === TagsMatch::Any->value ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function withoutNulls(array $values): array
    {
        return array_filter($values, static fn (mixed $value): bool => $value !== null);
    }
}
