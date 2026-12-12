<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Laravel\Facades;

use Fedoseev\Hindsight\Testing\HindsightFake;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Fedoseev\Hindsight\Hindsight withTimeout(float $seconds)
 * @method static array<string, mixed> health()
 * @method static array<string, mixed> version()
 * @method static \Fedoseev\Hindsight\Responses\RetainResponse retain(string $bankId, string|list<array<string, mixed>> $content, \DateTimeInterface|string|null $timestamp = null, ?string $context = null, ?string $documentId = null, array<string, string>|null $metadata = null, list<array{text: string, type?: string|null}>|null $entities = null, list<string>|null $tags = null, string|null $updateMode = null, bool $async = false, string|null $operationId = null, ?string $strategy = null, array<string, mixed> $options = [])
 * @method static \Fedoseev\Hindsight\Responses\RetainResponse retainBatch(string $bankId, list<array<string, mixed>> $items, bool $async = false, ?string $operationId = null)
 * @method static \Fedoseev\Hindsight\Responses\RecallResponse recall(string $bankId, string $query, list<string>|null $types = null, \Fedoseev\Hindsight\Budget|string $budget = \Fedoseev\Hindsight\Budget::Mid, int $maxTokens = 4096, list<string>|null $tags = null, \Fedoseev\Hindsight\TagsMatch|string $tagsMatch = \Fedoseev\Hindsight\TagsMatch::Any, \DateTimeInterface|string|null $queryTimestamp = null, bool $trace = false, array<string, mixed> $options = [])
 * @method static \Fedoseev\Hindsight\Responses\ReflectResponse reflect(string $bankId, string $query, \Fedoseev\Hindsight\Budget|string $budget = \Fedoseev\Hindsight\Budget::Low, ?int $maxTokens = null, array<string, mixed>|null $responseSchema = null, list<string>|null $tags = null, \Fedoseev\Hindsight\TagsMatch|string $tagsMatch = \Fedoseev\Hindsight\TagsMatch::Any, bool $includeFacts = false, array<string, mixed> $options = [])
 * @method static array<string, mixed> listMemories(string $bankId, ?string $type = null, ?string $search = null, list<string>|null $tags = null, ?int $limit = null, ?int $offset = null, array<string, mixed> $query = [])
 * @method static array<string, mixed> getMemory(string $bankId, string $memoryId)
 * @method static array{items: array<string, array<string, mixed>>, missing: list<string>} getMemories(string $bankId, array<array-key, string> $memoryIds)
 * @method static array<string, mixed> clearMemories(string $bankId, ?string $type = null)
 * @method static array<string, mixed> listBanks(?string $search = null, ?int $limit = null, ?int $offset = null)
 * @method static array<string, mixed> createBank(string $bankId, string|null $name = null, string|null $reflectMission = null, array<string, mixed> $options = [])
 * @method static array<string, mixed> updateBank(string $bankId, ?string $name = null, ?string $reflectMission = null, array<string, mixed> $options = [])
 * @method static array<string, mixed> getBankStats(string $bankId)
 * @method static array<string, mixed> getBankStatsSummary(string $bankId, \DateTimeInterface|string $from, \DateTimeInterface|string $until)
 * @method static array<string, mixed> deleteBank(string $bankId)
 * @method static array<string, mixed> listBankAliases(string $bankId)
 * @method static array<string, mixed> addBankAlias(string $bankId, string $alias, bool $primary = false)
 * @method static array<string, mixed> setPrimaryBankAlias(string $bankId, string $alias, bool $primary = true)
 * @method static array<string, mixed> removeBankAlias(string $bankId, string $alias)
 * @method static array<string, mixed> getBankConfig(string $bankId)
 * @method static array<string, mixed> updateBankConfig(string $bankId, array<string, mixed> $updates)
 * @method static array<string, mixed> resetBankConfig(string $bankId)
 * @method static array<string, mixed> listDocuments(string $bankId, ?string $search = null, list<string>|null $tags = null, ?int $limit = null, ?int $offset = null, ?string $cursor = null, array<string, mixed> $query = [])
 * @method static \Generator<int, array<string, mixed>> eachDocument(string $bankId, ?string $search = null, list<string>|null $tags = null, int $pageSize = 100, array<string, mixed> $query = [])
 * @method static array<string, mixed> getDocument(string $bankId, string $documentId)
 * @method static array<string, mixed> deleteDocument(string $bankId, string $documentId)
 * @method static array<string, mixed> createKnowledgeBank(string $bankId)
 * @method static array<string, mixed> listKnowledgeBanks(?string $search = null, ?int $limit = null, ?int $offset = null)
 * @method static array<string, mixed> getKnowledgeBank(string $bankId)
 * @method static array<string, mixed> deleteKnowledgeBank(string $bankId)
 * @method static array<string, mixed> ingestKnowledgeFiles(string $bankId, list<array{path: string, filename?: string|null, document_id?: string|null, tags?: list<string>, strategy?: string|null}> $files)
 * @method static array<string, mixed> ingestKnowledgeTexts(string $bankId, list<array{text: string, document_id?: string|null, filename?: string|null, tags?: list<string>, strategy?: string|null}> $items, bool $async = false)
 * @method static array<string, mixed> searchKnowledgeBank(string $bankId, ?string $query = null, ?int $maxTokens = null, list<string>|null $tags = null, \Fedoseev\Hindsight\TagsMatch|string $tagsMatch = \Fedoseev\Hindsight\TagsMatch::Any, list<string>|null $documentIds = null, array<string, mixed> $options = [])
 * @method static array<string, mixed> listKnowledgeDocuments(string $bankId, ?string $search = null, ?string $status = null, ?string $mediaType = null, list<string>|null $tags = null, ?int $limit = null, ?int $offset = null)
 * @method static array<string, mixed> getKnowledgeDocument(string $bankId, string $documentId)
 * @method static \Psr\Http\Message\ResponseInterface downloadKnowledgeDocument(string $bankId, string $documentId)
 * @method static void downloadKnowledgeDocumentToFile(string $bankId, string $documentId, string $destination, string $expectedSha256)
 * @method static array<string, mixed> deleteKnowledgeDocument(string $bankId, string $documentId)
 * @method static \Fedoseev\Hindsight\Responses\Operation getKnowledgeBankOperation(string $bankId, string $operationId)
 * @method static \Fedoseev\Hindsight\Responses\Operation waitForKnowledgeBankOperation(string $bankId, string $operationId, float $timeout = 60.0, float $interval = 0.5)
 * @method static array<string, mixed> createDirective(string $bankId, string $name, string $content, int $priority = 0, bool $isActive = true, list<string> $tags = [])
 * @method static array<string, mixed> listDirectives(string $bankId, list<string>|null $tags = null, ?bool $activeOnly = null, ?int $limit = null, ?int $offset = null)
 * @method static array<string, mixed> getDirective(string $bankId, string $directiveId)
 * @method static array<string, mixed> updateDirective(string $bankId, string $directiveId, array<string, mixed> $changes)
 * @method static mixed deleteDirective(string $bankId, string $directiveId)
 * @method static array<string, mixed> createMentalModel(string $bankId, string $name, string $sourceQuery, ?string $id = null, list<string> $tags = [], ?int $maxTokens = null, array<string, mixed> $options = [])
 * @method static array<string, mixed> listMentalModels(string $bankId, list<string>|null $tags = null, string|null $detail = null, ?int $limit = null, ?int $offset = null)
 * @method static array<string, mixed> searchMentalModels(string $bankId, string $query, ?int $limit = null, list<string>|null $tags = null, \Fedoseev\Hindsight\TagsMatch|string $tagsMatch = \Fedoseev\Hindsight\TagsMatch::Any)
 * @method static array<string, mixed> getMentalModel(string $bankId, string $mentalModelId, ?string $detail = null)
 * @method static array<string, mixed> updateMentalModel(string $bankId, string $mentalModelId, array<string, mixed> $changes)
 * @method static mixed deleteMentalModel(string $bankId, string $mentalModelId)
 * @method static array<string, mixed> refreshMentalModel(string $bankId, string $mentalModelId)
 * @method static array<string, mixed> getPageTree(string $bankId, list<string>|null $tags = null, \Fedoseev\Hindsight\TagsMatch|string $tagsMatch = \Fedoseev\Hindsight\TagsMatch::Any)
 * @method static array<string, mixed> createPage(string $bankId, string $name, string $sourceQuery, ?string $parentId = null, list<string> $tags = [], ?int $maxTokens = null, array<string, mixed> $options = [])
 * @method static array<string, mixed> createPageFolder(string $bankId, string $name, ?string $parentId = null)
 * @method static array<string, mixed> getPage(string $bankId, string $pageId)
 * @method static array<string, mixed> searchPages(string $bankId, string $query, ?int $limit = null, list<string>|null $tags = null, \Fedoseev\Hindsight\TagsMatch|string $tagsMatch = \Fedoseev\Hindsight\TagsMatch::Any)
 * @method static array<string, mixed> exportPages(string $bankId)
 * @method static array<string, mixed> updatePageNode(string $bankId, string $nodeId, array<string, mixed> $changes)
 * @method static mixed deletePageNode(string $bankId, string $nodeId)
 * @method static \Fedoseev\Hindsight\Responses\Operation getOperation(string $bankId, string $operationId)
 * @method static array<string, mixed> listOperations(string $bankId, string|null $status = null, ?int $limit = null, ?int $offset = null)
 * @method static array<string, mixed> cancelOperation(string $bankId, string $operationId)
 * @method static array<string, mixed> retryOperation(string $bankId, string $operationId)
 * @method static \Fedoseev\Hindsight\Responses\Operation waitForOperation(string $bankId, string $operationId, float $timeout = 60.0, float $interval = 0.5)
 * @method static array<string, mixed> createWebhook(string $bankId, string $url, ?string $secret = null, list<string>|null $eventTypes = null, ?bool $enabled = null, array<string, mixed>|null $httpConfig = null)
 * @method static array<string, mixed> listWebhooks(string $bankId, ?int $limit = null, ?int $offset = null)
 * @method static array<string, mixed> updateWebhook(string $bankId, string $webhookId, array<string, mixed> $changes)
 * @method static array<string, mixed> deleteWebhook(string $bankId, string $webhookId)
 * @method static array<string, mixed> listWebhookDeliveries(string $bankId, string $webhookId, ?int $limit = null, ?string $cursor = null)
 * @method static mixed request(string $method, string $path, array<array-key, mixed>|object|null $body = null, array<string, mixed> $query = [])
 * @method static \Fedoseev\Hindsight\Testing\HindsightFake remember(string $bankId, string|array<string, mixed> ...$memories)
 * @method static \Fedoseev\Hindsight\Testing\HindsightFake unavailable(int|null $times = null, int|null $status = null)
 * @method static \Fedoseev\Hindsight\Testing\HindsightFake available()
 * @method static \Fedoseev\Hindsight\Testing\HindsightFake reflectUsing(string|\Closure $answer)
 * @method static \Fedoseev\Hindsight\Testing\HindsightFake respondTo(string $method, string $path, array<array-key, mixed>|\Closure $response, int $status = 200)
 * @method static void assertRetained(string $bankId, \Closure|int|null $callback = null)
 * @method static void assertNotRetained(string $bankId, \Closure|null $callback = null)
 * @method static void assertNothingRetained()
 * @method static void assertRecalled(string $bankId, \Closure|int|null $callback = null)
 * @method static void assertNotRecalled(string $bankId, \Closure|null $callback = null)
 * @method static void assertReflected(string $bankId, \Closure|int|null $callback = null)
 * @method static void assertKnowledgeSearched(string $bankId, \Closure|int|null $callback = null)
 * @method static list<array<string, mixed>> retained(string $bankId, \Closure|null $callback = null)
 * @method static list<array<string, mixed>> recalls(string $bankId)
 *
 * @see \Fedoseev\Hindsight\Hindsight
 */
final class Hindsight extends Facade
{
    /**
     * Replace the client with an in-memory fake for this test, and get it back to seed or inspect it.
     *
     *     Hindsight::fake(['user-1' => ['Alice is on the Pro plan']]);
     *     // ... run the code under test ...
     *     Hindsight::assertRetained('user-1', fn (string $content) => str_contains($content, 'renew'));
     *
     * The agent middleware, the tools and the RetainMemory job all resolve the client from the container, so
     * they use the fake too.
     *
     * @param  array<string, list<string|array<string, mixed>>>  $memories  Memories recall finds, by bank.
     */
    public static function fake(array $memories = []): HindsightFake
    {
        $fake = new HindsightFake($memories);

        self::swap($fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return \Fedoseev\Hindsight\Hindsight::class;
    }
}
