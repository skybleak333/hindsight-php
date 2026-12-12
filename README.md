# Hindsight for PHP and Laravel

[![tests](https://github.com/skybleak333/hindsight-php/actions/workflows/tests.yml/badge.svg)](https://github.com/skybleak333/hindsight-php/actions/workflows/tests.yml)
[![PHP](https://img.shields.io/badge/php-8.2%2B-777bb4)](composer.json)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

A PHP client for [Hindsight](https://github.com/vectorize-io/hindsight), the open-source memory server for AI agents, and long-term memory for [Laravel AI SDK](https://github.com/laravel/ai) agents, [Laravel MCP](https://github.com/laravel/mcp) servers, and [Symfony AI](https://github.com/symfony/ai) and [Neuron AI](https://github.com/neuron-core/neuron-ai) agents.

A Laravel AI agent forgets everything when the conversation ends. With one middleware it remembers: before it answers, it recalls what it knows about the user; after it answers, it stores the exchange.

```php
use Fedoseev\Hindsight\Laravel\Ai\Memory;

class SupportAgent implements Agent, HasMiddleware
{
    use Promptable;

    public function __construct(private User $user) {}

    public function instructions(): string
    {
        return 'You are a friendly support agent.';
    }

    public function middleware(): array
    {
        return [Memory::bank("user-{$this->user->id}")];
    }
}
```

Monday: *"I'm on the Pro plan and I prefer short answers."* Friday, in a new conversation: *"When does my plan renew?"* The agent already knows the plan and answers briefly.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/how-it-works-dark.svg">
  <img alt="The Memory middleware recalls relevant memories from a Hindsight bank before the model answers, adds them to the agent's instructions, and retains the exchange afterwards, directly or from a queued job." src="docs/how-it-works-light.svg">
</picture>

- **Memory that waits out an outage.** With `->queue()`, the middleware and the Laravel retain tools hand writes to a worker. The worker retries while Hindsight is unavailable and uses the same operation ID on every attempt to avoid duplicate writes.
- **Memory for MCP clients.** The [tools for Laravel MCP servers](#memory-tools-for-mcp-servers) give Claude Desktop, Cursor and other MCP clients long-term memory, with a bank for each signed-in user.
- **Tests without a server.** `Hindsight::fake()` replaces the client with an in-memory server. Use it to test agent recalls, browse stored facts and verify that deleting one user's memory bank leaves the others intact.

**Why not `RemembersConversations`?** The Laravel AI SDK's own conversation memory replays the latest messages of one conversation, up to 100 by default (`maxConversationMessages()` in laravel/ai 1.3). A new conversation starts empty, and a long one loses its beginning. Hindsight keeps facts across conversations and recalls only the ones relevant to the current message. The two work together: `RemembersConversations` for the thread, `Memory` for what the agent should know about the user.

This is a community package. It is not affiliated with Vectorize, the company behind Hindsight.

## Contents

- [Installation](#installation)
- [Run a Hindsight server](#run-a-hindsight-server)
- [The client](#the-client)
- [Knowledge banks](#knowledge-banks)
- [Webhooks](#webhooks)
- [Laravel](#laravel)
- [Memory for Laravel AI SDK agents](#memory-for-laravel-ai-sdk-agents)
- [Memory tools for MCP servers](#memory-tools-for-mcp-servers)
- [Memory for Symfony AI agents](#memory-for-symfony-ai-agents)
- [Memory tools for Neuron AI agents](#memory-tools-for-neuron-ai-agents)
- [Queued retains](#queued-retains)
- [Errors](#errors)
- [Testing your application](#testing-your-application)
- [How this package is tested](#how-this-package-is-tested)
- [Compatibility](#compatibility)

## Installation

```bash
composer config repositories.hindsight-php vcs https://github.com/skybleak333/hindsight-php
composer require fedoseev/hindsight-php
```

The client needs PHP 8.2+ and works in any PHP project. The Laravel integration is discovered automatically. The agent memory needs [`laravel/ai`](https://github.com/laravel/ai) 1.x and PHP 8.3+. The MCP tools need [`laravel/mcp`](https://github.com/laravel/mcp) 1.x.

## Run a Hindsight server

The quickest way is Docker. It starts the API on port 8888 and the web UI on port 9999:

```bash
docker run -it --pull always --name hindsight -p 8888:8888 -p 9999:9999 \
  -e HINDSIGHT_API_LLM_API_KEY=$OPENAI_API_KEY \
  -v hindsight-data:/home/hindsight/.pg0 \
  ghcr.io/vectorize-io/hindsight:latest
```

Hindsight uses an LLM to turn what you store into facts. It supports OpenAI, Anthropic, Gemini, Groq, Ollama and many other providers. See the [installation guide](https://hindsight.vectorize.io/developer/installation) for all options, or use [Hindsight Cloud](https://vectorize.io/pricing) at `https://api.hindsight.vectorize.io`.

## The client

```php
use Fedoseev\Hindsight\Hindsight;

$hindsight = new Hindsight('http://localhost:8888', apiKey: getenv('HINDSIGHT_API_KEY') ?: null);

// Store a memory. The server extracts facts, entities and dates from it.
$hindsight->retain('my-bank', 'Alice works at Google as a software engineer.');

// Find what is relevant to a question.
$memories = $hindsight->recall('my-bank', 'What does Alice do?');

foreach ($memories as $memory) {
    echo $memory->text;   // "Alice works at Google as a software engineer"
}

// Let the server reason over everything it remembers.
echo $hindsight->reflect('my-bank', 'Tell me about Alice');
```

You do not need to create a bank first: retain and other writes create a missing bank with default settings. Reads of a bank nobody has written to answer `404`, and the agent middleware and tools treat that as "no memories yet". Method names and arguments follow the official [Python and TypeScript clients](https://hindsight.vectorize.io/sdks/python), so the Hindsight documentation applies directly.

### Retain

```php
use Fedoseev\Hindsight\Hindsight;

$hindsight->retain(
    'support',
    'The customer asked to move the delivery to Friday.',
    timestamp: new DateTimeImmutable('2026-10-28 14:00'),
    context: 'support chat',
    documentId: 'ticket-4521',
    tags: ['user:42'],
    metadata: ['channel' => 'chat'],
);

// Many items in one request. Keys can be camelCase or the API's snake_case.
$hindsight->retainBatch('support', [
    ['content' => 'Prefers email over phone.', 'tags' => ['user:42']],
    ['content' => 'Lives in Rotterdam.', 'tags' => ['user:42'], 'documentId' => 'profile-42'],
]);
```

Retain calls the server's LLM, so it can take a few seconds. Pass `async: true` to return at once and let the server work in the background:

```php
$response = $hindsight->retain('support', $transcript, async: true);

// Later, or in a queued job:
$operation = $hindsight->waitForOperation('support', $response->operationId, timeout: 60);
```

`waitForOperation()` throws `OperationFailedException` if the operation fails and `TimeoutException` if it is still running after the timeout. When an async batch mixes items with different retain strategies, the server splits it into several operations: then `operationId` is `null` and the IDs are in `operationIds`.

### Recall

```php
use Fedoseev\Hindsight\Budget;
use Fedoseev\Hindsight\TagsMatch;

$memories = $hindsight->recall(
    'support',
    'How does this customer want to be contacted?',
    budget: Budget::High,          // how hard to search: Low, Mid (default) or High
    maxTokens: 2048,               // upper bound for the size of the results
    types: ['world', 'experience'],
    tags: ['user:42'],
    tagsMatch: TagsMatch::AnyStrict, // only memories tagged user:42
);

$memories->texts();     // ['Prefers email over phone', ...]
$memories->toPrompt();  // "- Prefers email over phone\n- Lives in Rotterdam" for an LLM prompt
$memories->isEmpty();

$first = $memories->results[0];
$first->id; $first->text; $first->type; $first->occurredStart; $first->documentId; $first->tags;
```

Any other recall option goes into `options`, with the API's field names: `options: ['include' => ['chunks' => ['max_tokens' => 2000]]]`.

### Reflect

```php
$answer = $hindsight->reflect('support', 'Summarise this customer', tags: ['user:42'], includeFacts: true);

$answer->text;     // Markdown
$answer->basedOn;  // the memories the answer used

// Structured output
$answer = $hindsight->reflect('support', 'Where does the customer live?', responseSchema: [
    'type' => 'object',
    'properties' => ['city' => ['type' => 'string']],
    'required' => ['city'],
]);

$answer->structuredOutput; // ['city' => 'Rotterdam']
```

### Everything else

| Area | Methods |
|---|---|
| Banks | `listBanks`, `createBank`, `updateBank`, `getBankStats`, `getBankStatsSummary` (1.3.1+), `deleteBank`, `getBankConfig`, `updateBankConfig`, `resetBankConfig` |
| Bank aliases | `listBankAliases`, `addBankAlias`, `setPrimaryBankAlias`, `removeBankAlias` |
| Memories | `listMemories`, `getMemory`, `getMemories` (1.3.2+), `clearMemories` |
| Documents | `listDocuments`, `eachDocument`, `getDocument`, `deleteDocument` |
| Knowledge banks (Hindsight 1.3+) | `createKnowledgeBank`, `listKnowledgeBanks`, `getKnowledgeBank`, `deleteKnowledgeBank`, `ingestKnowledgeTexts`, `searchKnowledgeBank`, `listKnowledgeDocuments`, `getKnowledgeDocument`, `deleteKnowledgeDocument`, `getKnowledgeBankOperation`, `waitForKnowledgeBankOperation` |
| Directives | `createDirective`, `listDirectives`, `getDirective`, `updateDirective`, `deleteDirective` |
| Mental models | `createMentalModel`, `listMentalModels`, `searchMentalModels` (1.3.2+), `getMentalModel`, `updateMentalModel`, `deleteMentalModel`, `refreshMentalModel` |
| Pages (Hindsight 1.2.1+) | `getPageTree`, `createPage`, `createPageFolder`, `getPage`, `searchPages`, `exportPages`, `updatePageNode`, `deletePageNode` |
| Operations | `getOperation`, `listOperations`, `cancelOperation`, `retryOperation`, `waitForOperation` |
| Webhooks | `createWebhook`, `listWebhooks`, `updateWebhook`, `deleteWebhook`, `listWebhookDeliveries` |
| Server | `health`, `version` |

Bank settings such as the reflect mission and disposition live in the bank configuration since Hindsight 1.1 (the old profile endpoints answer `410 Gone`):

```php
$hindsight->createBank('support', name: 'Support', reflectMission: 'Help customers of an online shop.');
$hindsight->updateBankConfig('support', ['disposition_empathy' => 5]);
```

An alias is another id that reaches the same bank, so a bank can be renamed while clients move to the new id one by one. A failed operation, for example a retain that hit the LLM provider's rate limit, can be queued again:

```php
$hindsight->addBankAlias('support', 'helpdesk');            // requests to "helpdesk" now reach "support"
$hindsight->retryOperation('support', $failed->id);
```

Memories your application keeps for later, in a cache or a queued job, can be deleted or invalidated in the meantime. Read them again before quoting them. Hindsight 1.3.2 does it in one request per 100 IDs:

```php
$known = $hindsight->getMemories('support', $ticket->memory_ids);

$facts = array_filter($known['items'], fn (array $memory) => $memory['state'] === 'valid');
$ticket->forgetMemories($known['missing']); // deleted since, or not readable with this key
```

`eachDocument()` walks all documents of a bank and fetches a page only when the loop gets there:

```php
foreach ($hindsight->eachDocument('support', tags: ['source:wiki']) as $document) {
    if ($wiki->changedSince($document['id'], $document['updated_at'])) {
        $hindsight->retain('support', $wiki->text($document['id']), documentId: $document['id'], tags: ['source:wiki']);
    }
}
```

Documents come in the order they were first stored, so updating them in the loop does not move the next page. If the loop deletes documents, collect the IDs first with `iterator_to_array()`. Only Hindsight 1.3.2 and later on PostgreSQL resumes after the last document it returned; other servers count, and skip one for each document deleted.

Pages, new in Hindsight 1.2.1, put mental models into a tree of folders. The server writes a page in the background from its question with its LLM and keeps it up to date; you can read it as markdown, search all pages, or export them as markdown files:

```php
$folder = $hindsight->createPageFolder('support', 'Customers');
$page = $hindsight->createPage('support', 'Alice', 'What do we know about Alice?', parentId: $folder['id'], tags: ['user:42']);
$hindsight->waitForOperation('support', $page['operation_id']);

$markdown = $hindsight->getPage('support', $page['page_id'])['markdown'];
$found = $hindsight->searchPages('support', 'pro plan', limit: 5)['results'];

$hindsight->updatePageNode('support', $page['page_id'], ['parent_id' => null]); // move it to the root
```

For any endpoint without its own method, use `request()`. It returns the decoded JSON:

```php
$tags = $hindsight->request('GET', '/v1/default/banks/support/tags', query: ['limit' => 50]);
```

The client accepts any [PSR-18](https://www.php-fig.org/psr/psr-18/) HTTP client. Without one it uses Guzzle with a 120-second timeout, because synchronous retain and reflect wait for the server's LLM. For calls on a user's request path, take a copy with a shorter timeout:

```php
$hindsight = new Hindsight('https://api.hindsight.vectorize.io', apiKey: $key, httpClient: $myPsr18Client);

$fast = $hindsight->withTimeout(5); // a client you passed in keeps its own timeout
```

### Typos in options do not go unnoticed

Hindsight accepts parameters it does not know, ignores them and answers `200`. A misspelled option such as `max_token` therefore changes the result without any error. The server does name the ignored parameters in an `X-Ignored-Params` response header, and this client turns that header into a warning for any [PSR-3](https://www.php-fig.org/psr/psr-3/) logger:

```php
$hindsight = new Hindsight('http://localhost:8888', logger: $logger);

$hindsight->recall('support', 'plan', options: ['max_token' => 500]);
// warning: Hindsight ignored unknown parameters: max_token (POST /v1/default/banks/support/memories/recall)
```

In Laravel the warning goes to your default log channel without any setup.

## Knowledge banks

Hindsight 1.3 adds knowledge banks for policies, manuals and other source documents. Index Markdown directly and retrieve matching passages with their document IDs, filenames and positions. The server indexes this text for search without extracting memories from it. [Hindsight Knowledge Banks](https://hindsight.vectorize.io/developer/api/knowledge-banks)

```php
use Fedoseev\Hindsight\TagsMatch;

$hindsight->createKnowledgeBank('product-manuals');
$hindsight->ingestKnowledgeTexts('product-manuals', [[
    'document_id' => 'atlas-returns',
    'text' => 'Atlas kettles can be returned within fourteen days of delivery.',
    'tags' => ['approved'],
]]);

$found = $hindsight->searchKnowledgeBank(
    'product-manuals',
    'How many days do I have to return an Atlas kettle?',
    tags: ['approved'],
    tagsMatch: TagsMatch::AllStrict,
);

foreach ($found['results'] as $hit) {
    echo $hit['document_id'].' · '.$hit['index'].' · '.$hit['text'].PHP_EOL;
}
```

Text ingest runs synchronously by default. Pass `async: true` to queue the ingest, and use `waitForKnowledgeBankOperation()` with each distinct ID from `operation_ids`. Reuse a `document_id` to replace that source's text. Search can also filter by `documentIds` if the agent is working from a selected set of sources.

From a checkout with Composer dependencies installed, run [the complete example](examples/knowledge-bank.php) against a Hindsight 1.3 server at `http://127.0.0.1:8888` or set `HINDSIGHT_URL`. The example creates a temporary bank, prints the matched source and deletes the bank.

```sh
php examples/knowledge-bank.php
```

### Upload a PDF and cite a page

Run [the PDF example](examples/knowledge-bank-pdf.php) with SDK 0.19+, Hindsight 1.3 and Composer dependencies installed. It uploads the bundled two-page manual, finds the 14-day return policy on page 2, and checks the streamed download against the upload with SHA-256. The example prints the citation path and deletes its temporary bank afterward. Set `HINDSIGHT_URL` if your server listens at a different URL.

```sh
php examples/knowledge-bank-pdf.php
```

Run the same example with `--replace` to upload a revised PDF under the same document ID. Hindsight then finds the 18-day return rule at the same page 2 URL. Verification with the old SHA-256 rejects the revised bytes and keeps the previously saved copy. Verification with the new SHA-256 replaces it. The example uses a temporary bank and removes it when finished.

```sh
php examples/knowledge-bank-pdf.php --replace
```

`ingestKnowledgeFiles()` streams local files to Hindsight, which indexes them in the background. You can give each file a stable `document_id`, tags and an ingestion strategy. Hindsight returns the same operation ID for files queued together. Uploading the same file again with the same ID and settings may return it in `unchanged_document_ids` without scheduling another operation. [File ingest API](https://hindsight.vectorize.io/developer/api/knowledge-banks#ingest-files)

The client closes the multipart body and the local files it opened when the call returns or throws. If a custom HTTP client records upload bodies, capture their bytes during `sendRequest()`; retained request bodies are closed afterward. Retrying `ingestKnowledgeFiles()` opens fresh streams from the supplied paths.

```php
$upload = $hindsight->ingestKnowledgeFiles('product-manuals', [[
    'path' => '/srv/policies/atlas-manual.pdf',
    'document_id' => 'atlas-manual',
    'tags' => ['approved'],
]]);

foreach (array_unique($upload['operation_ids']) as $operationId) {
    $hindsight->waitForKnowledgeBankOperation('product-manuals', $operationId);
}

$found = $hindsight->searchKnowledgeBank(
    'product-manuals',
    'How long can I return my Atlas kettle?',
    documentIds: ['atlas-manual'],
);

foreach ($found['results'] as $hit) {
    printf("%s, page %d — %s#page=%d\n", $hit['filename'], $hit['page'], $hit['document_url'], $hit['page']);
}
```

The document URL is a path on your Hindsight server, and the PDF page number is one-based. Use the document ID to download the original file with the client's configured authentication.

```php
$original = $hindsight->downloadKnowledgeDocument('product-manuals', 'atlas-manual');
$body = $original->getBody();
```

The PSR-7 response includes the original bytes and headers such as `Content-Type`. The built-in HTTP client reads the file on demand, so you can copy the stream to disk or forward it to your application response. Close the body when you're done. A custom PSR-18 client controls how it reads the response. To stub a download, pass a closure returning a fresh PSR-7 response to the fake's `respondTo()` method.

To save a verified local copy, pass the SHA-256 of the approved file from an earlier upload or a saved catalog.

```php
$hindsight->downloadKnowledgeDocumentToFile(
    'product-manuals',
    'atlas-manual',
    '/srv/policies/atlas-manual.pdf',
    expectedSha256: $approvedSha256,
);
```

The method hashes the stream as it writes a temporary file in the destination directory. It replaces the destination in one rename after verification. If the stream breaks or the bytes differ, the previous copy is preserved and the temporary file is removed. Verification and write failures raise `DocumentDownloadException`. The destination directory must already exist. The saved file keeps the temporary file's permissions.

## Webhooks

Subscribe to `retain.completed` to react when Hindsight finishes storing a document. `createWebhook()` registers the receiver for a bank. `listWebhookDeliveries()` shows delivery status, attempt count and the last response status. Use its `next_cursor` to request the next page. [Hindsight webhook events](https://hindsight.vectorize.io/developer/api/webhooks)

```php
$hook = $hindsight->createWebhook(
    'support',
    'https://app.example.test/webhooks/hindsight',
    secret: $secret,
    eventTypes: ['retain.completed'],
);

$deliveries = $hindsight->listWebhookDeliveries('support', $hook['id'], limit: 10);
```

Pass the unmodified HTTP body and `X-Hindsight-Signature-V2` header to `WebhookEvent::verify()`. It authenticates the body with the webhook secret and checks the signed timestamp against a five-minute window by default. Verification errors throw `InvalidWebhookException`.

```php
use Fedoseev\Hindsight\WebhookEvent;

$event = WebhookEvent::verify($rawBody, $signatureV2, $secret);
```

Use the verified `$event->eventId` as the unique key in your handler. Hindsight retries deliveries with the same event ID and a fresh signature. [Delivery and retry behavior](https://hindsight.vectorize.io/developer/api/webhooks#delivery-and-retries)

To identify the retained document, supply `documentId` when calling `retain()` and use the signed `$event->bankId` and `$event->data['document_id']` in your handler. Do not match `$event->operationId` with the ID an async retain returned: up to Hindsight 1.3.2 the webhook carries the ID of an internal sub-operation ([#7447](https://github.com/hindsightai/hindsight/issues/7447)).

### Receive webhooks in Laravel

Set `HINDSIGHT_WEBHOOK_SECRET` to the secret you created the webhook with and route the receiver. Put it in `routes/api.php`, or exclude it from CSRF protection.

```php
use Fedoseev\Hindsight\Laravel\Http\ReceiveWebhook;

Route::post('webhooks/hindsight', ReceiveWebhook::class);
```

It checks the signature and dispatches an application event. Listen to it like to any other:

```php
use Fedoseev\Hindsight\Laravel\Events\WebhookReceived;

final class MarkNoteAsIndexed implements ShouldQueue
{
    public function handle(WebhookReceived $event): void
    {
        if ($event->webhook->type === 'retain.completed') {
            Note::where('document_id', $event->webhook->data['document_id'])->update(['indexed_at' => now()]);
        }
    }
}
```

| Delivery | Answer |
|---|---|
| First one | Listeners run, then `204`. |
| The same event again | `204`. Listeners do not run. |
| A listener threw | `500`. Hindsight delivers the event again, and all listeners run again. |
| Another delivery of the event is still being handled | `409`. Hindsight tries again later, so nothing is lost if that process dies. |
| Wrong or expired signature | `401`. |

Handled events are remembered for a day in your cache, longer than Hindsight keeps retrying. The cache has to be shared by all servers that receive webhooks; `HINDSIGHT_WEBHOOK_CACHE` selects another store. While you replace a secret, or when banks have their own, set `hindsight.webhooks.secret` to a list.

To test your listener through the route, sign a body yourself:

```php
$this->call('POST', 'webhooks/hindsight', content: $body, server: [
    'HTTP_X_HINDSIGHT_SIGNATURE_V2' => WebhookEvent::sign($body, config('hindsight.webhooks.secret')),
])->assertNoContent();
```

## Laravel

Add the server to `.env`:

```dotenv
HINDSIGHT_URL=http://localhost:8888
HINDSIGHT_API_KEY=
```

Check the connection:

```bash
php artisan hindsight:status
php artisan hindsight:status --bank=support
```

To check which memories the Laravel AI middleware would add for a message, run recall directly:

```bash
php artisan hindsight:recall support "When does my plan renew?" --tags=user:42 --tags=billing --tags-match=all_strict
```

The command prints each memory in prompt format and reports the result count. It uses the middleware's default retrieval budget (`low`) and token limit (1024). Tags match any supplied value and exclude untagged memories by default. Use `--budget`, `--max-tokens`, repeatable `--type`, and `--tags-match` to reproduce a different middleware configuration.

The client is a singleton in the container. Inject `Fedoseev\Hindsight\Hindsight` or use the facade:

```php
use Fedoseev\Hindsight\Laravel\Facades\Hindsight;

Hindsight::retain("user-{$user->id}", 'Upgraded to the Pro plan.', tags: ['billing']);
```

To change the timeout or add headers, publish the config:

```bash
php artisan vendor:publish --tag=hindsight-config
```

To add retries, a proxy or logging, bind your own PSR-18 client as `hindsight.http` before the client is first used.

### Laravel Boost

The package ships a [Laravel Boost](https://github.com/laravel/boost) guideline and an agent skill, `hindsight-php-agent-memory`, so a coding agent in your project knows how to add memory to an agent, queue retains and test with `Hindsight::fake()`. Run `php artisan boost:install` and pick `fedoseev/hindsight-php` from the third-party list, or add it to `packages` in `boost.json`. Boost then adds the guideline to your agent's guideline file (for example `CLAUDE.md`) and copies the skill into the agent's skills directory.

## Memory for Laravel AI SDK agents

### The middleware

`Memory` is an [agent middleware](https://laravel.com/docs/ai-sdk). On every run it does two things:

1. **Before the first step**, it recalls memories relevant to the user's message and adds them to the agent's instructions:

   ```
   You are a friendly support agent.

   # Relevant Memories
   The following information from long-term memory may be relevant:

   - Alice is on the Pro plan (2026-09-01)
   - Alice prefers short answers
   ```

   The memories stay in the instructions for every step of the run, including the steps after tool calls.

2. **After the step that ends the run**, it retains the exchange as a short transcript: a `USER:` line with the message and an `ASSISTANT:` line with the answer. It uses the same rule as the Laravel AI loop to decide that a run has ended. A step that asks for tools is never stored, so a run that pauses for tool approval is stored once, when it finishes. Streamed answers are stored once the stream has been read. For agents with structured output, the `ASSISTANT:` line is the JSON the model returned.

```php
public function middleware(): array
{
    return [
        Memory::bank('support')
            ->tags(["user:{$this->user->id}"])           // only this user's memories, and tag what is stored
            ->recallBudget(Budget::Mid, maxTokens: 2048) // default: Low, 1024 tokens
            ->document("conversation-{$this->conversationId}") // append each exchange to one document
            ->context('Support chat on example.com'),     // helps the server extract better facts
    ];
}
```

| Method | What it does |
|---|---|
| `recallBudget($budget, $maxTokens, $types)` | How hard recall searches and how much it may add. Default `Budget::Low` and 1,024 tokens, to keep latency down. |
| `formatRecallUsing($formatter)` | Filter, reorder or cite recalls before adding them to the agent's instructions. |
| `tags($tags, $match)` | Recall only memories with these tags and tag the stored exchanges. Untagged memories are left out by default (`TagsMatch::AnyStrict`), so a bank shared by many users does not mix them up. Pass `TagsMatch::Any` to include untagged memories, such as knowledge every user should get. |
| `document($id)` | Append every exchange to one document (`update_mode: append`) instead of storing each separately. |
| `context($text)` | Describe the source of the conversations. |
| `withoutRecall()` / `withoutRetain()` | Use only one half. |
| `retainSynchronously()` | Wait for fact extraction. By default retains are async, so the user does not wait. |
| `queue($connection, $queue)` | Store each exchange from a queue worker, with retries. See [Queued retains](#queued-retains). |
| `timeout($seconds)` | How long to wait for Hindsight. Default 10 seconds for recall and async retains; a synchronous retain uses the client's timeout. |
| `throwOnError()` | Fail the run when Hindsight fails. See below. |
| `using($client)` | Use a specific client instead of the container's. |

Memory is best effort by default. If Hindsight is down, too slow or answers with an error, the middleware reports the exception through Laravel's exception handler and the agent answers without memory. A hung server costs at most the 10-second timeout, not the client's 120 seconds. If you bound your own HTTP client as `hindsight.http`, its own timeout applies instead, so give it one. Call `throwOnError()` if a run without memory is worse than no run.

List `Memory` first in `middleware()`. Then it sees each step as the model finally answers it, even when another middleware asks the model again.

Use `formatRecallUsing()` when the application decides which sources belong in the prompt. The closure receives a `RecallResponse` once per run with results. Return a string for the memory block, or `null` to omit it. If the closure throws, the run stops before generation. [Memory Policy Audit](https://github.com/skybleak333/memory-policy-audit) uses this hook to check effective dates and cite approved policy revisions.

### The tools

Sometimes the agent should decide itself when to look something up or what is worth keeping. Give it the tools:

```php
use Fedoseev\Hindsight\Laravel\Ai\Tools\Recall;
use Fedoseev\Hindsight\Laravel\Ai\Tools\Reflect;
use Fedoseev\Hindsight\Laravel\Ai\Tools\Retain;

public function tools(): iterable
{
    $bank = "user-{$this->user->id}";

    return [
        Recall::bank($bank),   // recall_memory: search memory
        Retain::bank($bank),   // retain_memory: store a fact the agent finds important
        Reflect::bank($bank),  // reflect_memory: reason over everything in memory
    ];
}
```

With Hindsight 1.2.1 or later, `SearchPages` (`search_pages`) and `ReadPage` (`read_page`) let the agent find and read the bank's [pages](#everything-else) too.

Each tool takes `tags()` (strict by default, like the middleware), `timeout()`, `using()` and `named()` (to rename it, for example when an agent has tools for two banks). `Recall` and `Reflect` take `budget()`. The default timeouts are 15 seconds for `Recall` and `Retain` and 60 for `Reflect`, which runs the server's LLM. When Hindsight fails, a tool returns the error to the model instead of ending the run, so the agent can still answer.

The middleware and the tools work together. A common setup is the middleware for automatic memory plus `Retain` for facts the agent should keep on purpose.

Use `Retain::bank($bank)->queue()` to save those facts through a Laravel worker. The tool reports that the fact was accepted for storage, and the worker delivers it to Hindsight. Use `->queue('redis', 'memory')` to override the connection and queue. A queued tool uses the Hindsight client from the container and cannot be combined with `using()` or `synchronously()`.

## Memory tools for MCP servers

With [Laravel MCP](https://github.com/laravel/mcp), your app can be an MCP server for clients like Claude Desktop or Cursor. The same three tools exist for it, so the client gets long-term memory stored in your Hindsight:

```php
use Fedoseev\Hindsight\Laravel\Mcp\Tools\Recall;
use Fedoseev\Hindsight\Laravel\Mcp\Tools\Reflect;
use Fedoseev\Hindsight\Laravel\Mcp\Tools\Retain;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server;

class AssistantServer extends Server
{
    protected function boot(): void
    {
        // A bank for each user, picked on every call.
        $bank = fn (Request $request): string => 'user-'.$request->user()->getAuthIdentifier();

        $this->tools = [
            Recall::bank($bank),
            Retain::bank($bank),
            Reflect::bank($bank),
        ];
    }
}
```

```php
// routes/ai.php
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/assistant', AssistantServer::class)->middleware('auth:sanctum');
```

With Hindsight 1.2.1 or later, two more tools let the client use the bank's [pages](#everything-else): `SearchPages` (`search_pages`) finds pages by a few words, and `ReadPage` (`read_page`) returns a page as markdown. A `ReadPage` limited with `tags()` does not return pages outside those tags, even when the client asks for one by id.

`bank()` takes a bank ID or a closure that gets the MCP request. Everything else works as with the agent tools: `tags()`, `timeout()`, `using()`, `named()`, and `budget()` on `Recall` and `Reflect`. The tools validate their arguments, and tell the client that `recall_memory` and `reflect_memory` only read and that `retain_memory` is not destructive: it only adds memories.

`Retain::bank($bank)->queue()` also works for MCP. It resolves the bank during the tool call and puts the resulting bank ID, tags and content on the job.

The same tool objects work in [Prism](https://github.com/prism-php/prism), which accepts Laravel MCP tools (checked with Prism 0.103). The model then gets the same tools as an MCP client:

```php
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;

$bank = 'user-'.auth()->id();

$response = Prism::text()
    ->using($provider, $model)
    ->withTools([Tool::make(Recall::bank($bank)), Tool::make(Retain::bank($bank))])
    ->withMaxSteps(3)
    ->withPrompt($message)
    ->asText();
```

When Hindsight fails, the tool returns an error result and reports the exception. The client sees `Memory is unavailable right now.` The full message is shown only with `APP_DEBUG=true`, because the answer leaves your app. laravel/mcp does the same for other exceptions thrown by tools.

## Memory for Symfony AI agents

In a Symfony app, register the bundle to get the client as a service, configured like the Laravel config file:

```php
// config/bundles.php
return [
    // ...
    Fedoseev\Hindsight\Symfony\HindsightBundle::class => ['all' => true],
];
```

```yaml
# config/packages/hindsight.yaml
hindsight:
    url: '%env(HINDSIGHT_URL)%'
    api_key: '%env(default::HINDSIGHT_API_KEY)%'
    # timeout: 120
    # headers: { X-Tenant: acme }
    # http_client: my_psr18_client   # service ID; Guzzle is used without one
```

`Fedoseev\Hindsight\Hindsight` is then autowired wherever a service asks for it, and the app's logger gets the client's warnings.

[Symfony AI](https://github.com/symfony/ai) agents get the same memory from `HindsightMemory` (needs `symfony/ai-agent` 0.15 or 1.0). One object does both halves: as a memory provider it recalls what the bank knows about the user's latest message before the model answers, and as an output processor it retains the exchange after:

```php
use Fedoseev\Hindsight\Hindsight;
use Fedoseev\Hindsight\Symfony\Ai\HindsightMemory;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Memory\MemoryInputProcessor;

$hindsight = new Hindsight('http://localhost:8888');
$memory = new HindsightMemory($hindsight, 'user-42');

$agent = new Agent($platform, 'gpt-5-mini', [new MemoryInputProcessor([$memory])], [$memory]);
```

The memories go into the system prompt under the agent's "Conversation Memory" section. `['use_memory' => false]` in the call options skips the recall, as for any memory provider; the exchange is still retained unless you pass `retain: false`.

Pass `recallFormatter` to verify sources and attach citations before the recalled memories reach the model. The closure receives a `RecallResponse` when Hindsight finds memories. Return `null` or blank text to omit the memory block. An exception from the formatter reaches the caller before the model runs.

```php
// $context resolves recalled document IDs against an approved policy catalog.
$memory = new HindsightMemory($hindsight, 'support-policies', retain: false, recallFormatter: $context(...));
```

[Memory Policy Audit](https://github.com/skybleak333/memory-policy-audit) provides a formatter that follows source revisions and adds the approved excerpt with its citation.

In a Symfony app the agent is a shared service, so give the bank as a closure, called on every recall and retain. For an agent that also answers anonymous visitors, return a bank for them too: an error thrown by the closure stops the agent's call.

```php
$memory = new HindsightMemory(
    $hindsight,
    // here the agent answers signed-in users only
    fn (): string => 'user-'.$security->getUser()->getUserIdentifier(),
    tags: ['app:support'],
    logger: $logger,
);
```

The other named arguments work like the options of the Laravel middleware: `tags` and `tagsMatch`, `budget`, `maxTokens` and `types` for recall, `context`, `recall: false` or `retain: false`, `async: false` to wait until Hindsight has extracted the facts, `timeout`, `throw` and `bus` to [store through Messenger](#queued-retains-with-symfony-messenger). Recall and an async retain wait 10 seconds by default, a retain with `async: false` the client's own timeout. There is no `document()`.

Without `throw`, a failed recall or retain is logged as a warning to the `logger` you pass (nothing is logged without one), and the agent answers without memory. The first conversation of a new user, whose bank does not exist yet, is not an error.

The agent's runner reads a streamed answer and runs the tool calls before the output processors, so the processor retains the final answer in both cases. For a stream, that happens after its last chunk, inside the loop that reads it. When the model also returns reasoning, only the answer's text is retained.

### Memory tools for Symfony AI agents

To let the model decide when to look something up or what to remember, give the agent the tools instead of, or next to, `HindsightMemory`. `Recall` (`recall_memory`), `Retain` (`retain_memory`) and `Reflect` (`reflect_memory`) carry `#[AsTool]`, so they go into a `Toolbox` like any other tool:

```php
use Fedoseev\Hindsight\Symfony\Ai\Tools\Recall;
use Fedoseev\Hindsight\Symfony\Ai\Tools\Reflect;
use Fedoseev\Hindsight\Symfony\Ai\Tools\Retain;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Toolbox\Toolbox;

// as above, for an agent that answers signed-in users only
$bank = fn (): string => 'user-'.$security->getUser()->getUserIdentifier();

$toolbox = new Toolbox([
    new Recall($hindsight, $bank),
    new Retain($hindsight, $bank),
    new Reflect($hindsight, $bank), // needs a Hindsight server with an LLM
]);

$agent = new Agent($platform, 'gpt-5-mini', toolbox: $toolbox);
```

They take the bank, `tags` and `tagsMatch` like `HindsightMemory`, and `budget` (recall and reflect), `maxTokens` (recall), `async` and `bus` (retain), `timeout` and `logger` as named arguments. Their texts and defaults are the same as in the [Laravel AI SDK tools](#the-tools): a recall gives the memories most relevant first, a new user's empty bank is "No relevant memories found.", and when Hindsight fails the model gets `Memory is unavailable: ...` and can answer without memory; the error is logged as a warning to the `logger` you pass.

`#[AsTool]` gives each tool a fixed name, so two `Recall` tools for two banks would both be `recall_memory`, and the toolbox would send every call to one of them. Register the second one under its own name:

```php
use Symfony\AI\Agent\Toolbox\ToolFactory\ChainFactory;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Agent\Toolbox\ToolFactory\ReflectionToolFactory;

$teamRecall = new Recall($hindsight, 'team');
$factory = (new MemoryToolFactory())->addTool($teamRecall, 'recall_team_memory', "Search the team's shared memory.");

$toolbox = new Toolbox(
    [new Recall($hindsight, $bank), $teamRecall],
    new ChainFactory([$factory, new ReflectionToolFactory()]),
);
```

### Queued retains with Symfony Messenger

By default an exchange is sent to Hindsight during the request, and it is lost when the API is unavailable. With `symfony/messenger`, give `HindsightMemory` (or the `Retain` tool) the message bus and a worker stores it:

```php
$memory = new HindsightMemory($hindsight, $bank, bus: $bus);
```

You can also dispatch the message yourself:

```php
use Fedoseev\Hindsight\Symfony\Messenger\RetainMemory;

$bus->dispatch(new RetainMemory("user-{$user->getId()}", 'Upgraded to the Pro plan.', tags: ['billing']));
```

`HindsightBundle` registers the handler. Route the message to a transport whose retries outlast an outage. These span about 37 minutes; Messenger's defaults give up after 7 seconds:

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        failure_transport: failed
        transports:
            failed: 'doctrine://default?queue_name=failed'
            memory:
                dsn: '%env(MESSENGER_TRANSPORT_DSN)%'
                options: { queue_name: memory }
                retry_strategy: { max_retries: 5, delay: 10000, multiplier: 6, max_delay: 900000 }
        routing:
            Fedoseev\Hindsight\Symfony\Messenger\RetainMemory: memory
```

- **A retry never stores the memory twice.** The message carries its operation ID. If Hindsight got the first attempt and only the answer was lost, the next one returns the same operation. Pass `operationId` yourself when your code can dispatch the same event more than once.
- **The memory keeps its time.** The message carries the moment it was created, not the one a worker got to it.
- **A retry that cannot help is skipped.** A wrong API key or a rejected request goes to the failure transport at once. A refused connection, a timeout, `408`, `429` and `5xx` follow the retry strategy.

The message is handled once Hindsight has accepted it. Facts are extracted on the server afterwards; see [Queued retains](#queued-retains) for operations that fail there.

### Receive webhooks in Symfony

With `symfony/webhook`, the bundle registers a parser that checks the signature of Hindsight webhooks:

```yaml
# config/packages/webhook.yaml
framework:
    webhook:
        routing:
            hindsight:
                service: Fedoseev\Hindsight\Symfony\Webhook\HindsightRequestParser
                secret: '%env(HINDSIGHT_WEBHOOK_SECRET)%'
```

Create the webhook with the URL `https://your-app.example/webhook/hindsight` and the same secret, and consume the events:

```php
use Fedoseev\Hindsight\Symfony\Webhook\HindsightEvent;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

#[AsRemoteEventConsumer('hindsight')]
final class NoteIndexed implements ConsumerInterface
{
    public function consume(RemoteEvent $event): void
    {
        if ($event instanceof HindsightEvent && $event->webhook->type === 'retain.completed') {
            $this->notes->markIndexed($event->webhook->data['document_id']);
        }
    }
}
```

Hindsight may deliver an event more than once, and `$event->getId()` stays the same. Store it with your own write if handling the event twice would matter.

## Memory tools for Neuron AI agents

For [Neuron AI](https://github.com/neuron-core/neuron-ai) agents (needs `neuron-core/neuron-ai` 4.1 or later), `HindsightToolkit` gives the model the same three tools on one bank, `recall_memory`, `retain_memory` and `reflect_memory`, plus guidelines in the system prompt that tell it to recall before answering questions about the past and to store lasting facts:

```php
use Fedoseev\Hindsight\Neuron\HindsightToolkit;
use NeuronAI\Chat\Messages\UserMessage;

// SupportAgent extends NeuronAI\Agent\Agent and defines provider() and instructions() as usual
$agent = SupportAgent::make()
    ->setThreadId($threadId)
    ->addTool(new HindsightToolkit($hindsight, "user-{$user->id}"));

$agent->chat(new UserMessage('When does my plan renew?'));
```

The bank can also be a closure that returns it, `tags` are given to stored memories and required on recalled ones, and `logger` takes a PSR-3 logger for Hindsight errors. Reflect needs a Hindsight server with an LLM; leave it out with `->exclude([Reflect::class])`, as with any Neuron toolkit. For other options, use the tools on their own: `Fedoseev\Hindsight\Neuron\Tools\Recall`, `Retain` and `Reflect` take the same named arguments as the [Symfony AI tools](#memory-tools-for-symfony-ai-agents). Their texts and defaults match the Laravel AI SDK tools, and when Hindsight fails the model gets `Memory is unavailable: ...` and the error goes to the `logger` you pass.

## Queued retains

By default the middleware stores each exchange during the run, and when the Hindsight API is unavailable that exchange is lost: the error is reported and the agent goes on. Add `queue()` and the exchange is stored by a queued job instead:

```php
public function middleware(): array
{
    return [Memory::bank("user-{$this->user->id}")->queue()];
}
```

The job is `Fedoseev\Hindsight\Laravel\Jobs\RetainMemory`. You can dispatch it yourself, for example from an event listener:

```php
use Fedoseev\Hindsight\Laravel\Jobs\RetainMemory;

RetainMemory::dispatch("user-{$user->id}", 'Upgraded to the Pro plan.', tags: ['billing']);
```

What the job does:

- **Retries while the Hindsight API is unavailable.** A refused connection, a timeout, an interrupted response body, `408`, `429` or a `5xx` answer sends the job back to the queue: six attempts, 10 seconds, 1, 5, 15 and 15 minutes apart, so a memory gets through an outage of about half an hour. Attempts before the last go back with a warning in the log; only a failure on the last attempt is reported, so an outage does not send six exceptions per memory to your error tracker.
- **Reuses the operation ID on every attempt.** Each job gets a fresh UUID by default. Hindsight returns the original operation when an async retain repeats its ID, including after a lost response. [Hindsight retry contract](https://hindsight.vectorize.io/developer/api/retain#safe-retries-with-operation_id)
- **Keeps the time of the conversation.** The job sends the time it was dispatched as the memory's timestamp, so an exchange that waited in the queue during an outage is not dated by the moment a worker got to it.
- **Fails at once when a retry cannot help.** A wrong API key (`401`/`403`), a rejected request (other `4xx`) or a malformed `HINDSIGHT_URL` fails the job without retries and reports the exception, so it reaches your error tracker and not only the `failed_jobs` table.

If your listener can dispatch the same event more than once, pass a UUID stored with that event. Reuse it for the same retain and allocate a different UUID for each distinct write.

```php
RetainMemory::dispatch(
    "user-{$user->id}",
    'Upgraded to the Pro plan.',
    documentId: 'billing-history',
    updateMode: 'append',
    timestamp: $event->occurredAt,
    operationId: $event->memoryOperationId,
);
```

The job is done once Hindsight has accepted the retain. Fact extraction then runs on the server, and if it fails there, for example because the server's LLM provider is down, the server retries a few times and marks the operation failed. The job cannot see that. Find such operations with `listOperations($bank, status: 'failed')` and queue them again with `retryOperation()`.

Set the connection, queue and retry policy in `config/hindsight.php`, or pass the connection and queue to `queue()`:

```dotenv
HINDSIGHT_QUEUE_CONNECTION=redis
HINDSIGHT_QUEUE=memory
HINDSIGHT_QUEUE_TRIES=6
HINDSIGHT_QUEUE_ENCRYPT=true   # the job carries the conversation; encrypt it in the queue with APP_KEY
```

```php
Memory::bank('support')->queue('redis', 'memory');
```

Some combinations behave differently:

- Queued retains are always async on the server, so `queue()` and `retainSynchronously()` cannot be combined.
- The worker gets the client from the container, so `queue()` cannot be combined with `using()`. Bind the client you need as `Fedoseev\Hindsight\Hindsight` instead.
- On the `sync` queue driver there are no retries: the job runs once during the run, and its errors are reported, or thrown with `throwOnError()`, as without `queue()`. The `deferred` and `background` drivers are built on `sync`: they also run the job once, after the response, where `throwOnError()` has no effect.
- With `document()`, exchanges of one conversation can be appended out of order when an attempt is retried or several workers run. Each exchange is sent with the time it was dispatched.

## Errors

Every exception implements `Fedoseev\Hindsight\Exceptions\HindsightException`.

| Exception | When |
|---|---|
| `ConfigurationException` | The URL is not an http(s) URL. Thrown when the client is created. |
| `QueueDispatchException` | A Laravel retain tool could not enqueue a memory. The tool reports it and returns an error. |
| `ConnectionException` | The server could not be reached, timed out, or its success response body could not be read. |
| `AuthenticationException` | 401 or 403: the API key is missing or wrong. |
| `NotFoundException` | 404: the bank, document or other resource does not exist. |
| `ValidationException` | 422: the server rejected the request. `errors()` lists the fields. |
| `ApiException` | Any other error status. Has `statusCode` and `body`. The three above extend it. |
| `UnexpectedResponseException` | A success status with a body that is not JSON, for example when the URL points at the web UI. |
| `InvalidWebhookException` | The webhook signature, timestamp or payload failed validation. |
| `OperationFailedException`, `TimeoutException` | From `waitForOperation()`. |

API error messages use the server's explanation when available, otherwise the HTTP reason phrase. If reading an error response fails, `statusCode` and the exception type are preserved, and `body` is `null`:

```
Hindsight API error 422: body.items.0.content: Field required
```

## Testing your application

`Hindsight::fake()` replaces the client with an in-memory server. Seed what recall should find, run your code, then assert what was stored and searched:

```php
use Fedoseev\Hindsight\Laravel\Facades\Hindsight;

public function test_the_agent_uses_what_it_remembers(): void
{
    Hindsight::fake([
        'user-1' => ['Alice is on the Pro plan'],
    ]);
    SupportAgent::fake(['Your Pro plan renews on 1 December.']);

    (new SupportAgent($alice))->prompt('When does my plan renew?');

    Hindsight::assertRecalled('user-1', fn (string $query) => $query === 'When does my plan renew?');
    Hindsight::assertRetained('user-1', fn (string $content) => str_contains($content, 'renews on 1 December'));
}
```

The middleware, the tools and the `RetainMemory` job get the client from the container, so they all use the fake. Outside Laravel, create `new HindsightFake([...])` from `Fedoseev\Hindsight\Testing` and pass it wherever you pass the client.

| Method | What it does |
|---|---|
| `assertRetained($bank, $callback)` | A memory was stored in the bank. The callback gets the content and the item with the API's keys (`tags`, `document_id`, …) and returns whether it is the one; any truthy value counts. Pass an integer instead to assert how many. |
| `assertNotRetained($bank, $callback)`, `assertNothingRetained()` | The opposite. |
| `assertRecalled($bank, $callback)`, `assertNotRecalled($bank)` | The bank was searched. The callback gets the query and the request. |
| `assertReflected($bank, $callback)` | Reflect was called on the bank. |
| `retained($bank)`, `recalls($bank)` | What was stored and searched, to inspect it yourself. |
| `remember($bank, ...$memories)` | Seed more memories. A memory is its text, or an array such as `['text' => '…', 'tags' => ['user:1'], 'type' => 'experience']`. |
| `reflectUsing($answer)` | What reflect answers: a string, or a closure that gets the query and the bank. |
| `listMemories($bank, ...)` | Browse stored facts, newest inserted first. Supports limit, offset, type, substring search over text and context, document ID, and tag matching. |
| `getMemories($bank, $ids)` | Read stored facts by ID. Deleted ones, and those of a replaced document, are listed as missing. Every other one is `valid`: to test an invalidated memory, stub the answer with `respondTo()`. |
| `deleteBank($bank)` | Drop that bank's facts, documents and operations. Repeating the call reports zero deleted items. |
| `unavailable($times, $status)`, `available()` | Make requests fail as if Hindsight were down: a refused connection, or `$status` such as `503`. Without `$times`, until `available()`. |
| `respondTo($method, $path, $response)` | Answer an endpoint the fake does not simulate. `*` matches one path segment. |

The fake follows the server where a test depends on it:

- A bank nobody wrote to answers `404` with the server's message, so you test the first conversation of a new user as it will happen.
- Tag filters (`any`, `all`, `any_strict`, `all_strict`, `exact`) select the same memories as on the server.
- A retain with a `document_id` replaces that document unless it appends.
- Listing applies filters before counting and paging. The fake counts stored facts and their documents when a bank is deleted. Retain and recall assertions still see the request history.
- An async retain repeated with the same operation ID stores nothing new, and an operation ID used in another bank answers `409`.
- These retains are rejected with the server's status: `422` for an operation ID that is not a UUID, a timestamp that is not ISO 8601 (or `unset`), a tag or metadata value that is not a string, or an unknown `update_mode`, and `400` for an append without a `document_id`. Other invalid fields are not checked.

It is simpler than the server on purpose: a stored item becomes one memory with its text as sent (no fact extraction), recall returns every memory that passes the filters in the order they were stored (no ranking, no token budget), and async work is finished at once. An endpoint the fake does not simulate throws a `LogicException` instead of answering something made up.

For a test that depends on list ordering by timestamp, a time window, linked entities or curation state, stub the list response with `respondTo()`.

### Test code that uses Knowledge Banks

The same fake supports text documents in Hindsight 1.3 Knowledge Banks. Create a bank, index a fixture, then call your application's search as usual.

```php
Hindsight::fake();
Hindsight::createKnowledgeBank('product-manuals');
Hindsight::ingestKnowledgeTexts('product-manuals', [[
    'document_id' => 'atlas-returns',
    'text' => 'Atlas kettles can be returned within fourteen days of delivery.',
    'tags' => ['approved'],
]]);

$hits = Hindsight::searchKnowledgeBank('product-manuals', 'Can I return an Atlas kettle?', tags: ['approved']);
Hindsight::assertKnowledgeSearched('product-manuals', fn (string $query) => $query === 'Can I return an Atlas kettle?');
$this->assertSame('atlas-returns', $hits['results'][0]['document_id']);
```

The fake stores one passage per document. Search returns every passage that passes the document, tag and media-type filters, in insertion order. It does not score the query, split text or apply a token budget. Stub multimodal search, ingest strategies and exact ranking with `respondTo()`.

Ingest with the same document ID replaces the old text. Sending the same text, filename and tag set is a no-op. Queued ingests finish immediately, so you can exercise `waitForKnowledgeBankOperation()`. Listing and deleting operate on the same stored documents.

To check a single HTTP call yourself, bind any PSR-18 client as `hindsight.http` before the client is first used, for example Guzzle's `MockHandler`.

## How this package is tested

- **OpenAPI checks validate requests and responses** against the pinned [1.1.0](tests/Fixtures/openapi-1.1.0.json), [1.2.1](tests/Fixtures/openapi-1.2.1.json) and [1.3.2](tests/Fixtures/openapi-1.3.2.json) documents, each call against the oldest one that has it. For knowledge banks, unit tests check the outgoing request and the integration test validates it against the running 1.3 server's OpenAPI document. The schema checks reject misspelled fields the server would otherwise ignore.
- **CI starts real Hindsight 1.1.0, 1.2.0, 1.2.1, 1.2.3, 1.3.0 and 1.3.2 servers** (`hindsight-api-slim` with local ONNX embeddings and no LLM) and runs the integration suite against them, including a Laravel AI agent and a Symfony AI agent that each remember a fact from one conversation in the next. The 1.3 jobs also run the Markdown and PDF examples end to end.
- **The fake is checked against the same OpenAPI document and against real servers.** A unit test validates the request and response for each endpoint the fake simulates. The integration suite compares tag filters, document replacement, missing banks, pagination, reading memories by ID, bank deletion, rejected retains and accepted timestamps with the real servers.
- **Webhook deliveries of the real servers are replayed against the Laravel receiver and the Symfony parser.** The test receiver refuses the first delivery, the server signs and sends the event again, and in Laravel both together dispatch one application event.
- **The Symfony bundle runs in a booted application.** `messenger:consume` retries a memory through an outage with one operation ID and sends a `401` to the failure transport, and a signed webhook travels from the route to a consumer.
- **Queued retains run through Laravel's `queue:work --once` command** on the database queue driver, inside the test process with time travel: a job released while Hindsight answers `503` is stored once it is back, a retry after a lost answer sends the same operation ID, only the last failed attempt is reported, and a `401` fails the job without retries. Against a real server, a job run twice is one operation and one memory, while the same async retain sent twice without an operation ID stores two copies.
- PHPStan at level 9. The client reads response fields without trusting their types, so an unexpected value from the server becomes `null` instead of a `TypeError`.

Without an LLM the server cannot run reflect or mental models, so those are covered by the OpenAPI-checked unit tests only.

## Compatibility

| | Versions | Tested in CI |
|---|---|---|
| PHP | 8.2+ (client), 8.3+ (Laravel AI) | 8.2, 8.3, 8.4, 8.5 |
| Laravel | 12, 13 | 12, 13 |
| Laravel AI SDK | 1.x | latest and lowest allowed |
| Laravel MCP | 1.x | latest and lowest allowed |
| Symfony AI agent | 0.15, 1.0 | 0.15 and 1.0.0-BETA1 |
| Symfony (bundle, Messenger, Webhook) | 7.3+, 8 | 7.4 and the latest 8 |
| Neuron AI | 4.1+ | latest and lowest allowed |
| Hindsight API | 1.1, 1.2, 1.3 (pages need 1.2.1, knowledge banks need 1.3) | 1.1.0, 1.2.0, 1.2.1, 1.2.3, 1.3.0, 1.3.2 |
| Guzzle | 7.15+, 8 | 7 and 8 |

## Contributing

Issues and pull requests are welcome. Run the tests with `composer test` and PHPStan with `composer analyse`. To run the integration suite, start a Hindsight server on `127.0.0.1:8888` and run `composer test:integration`. The integration tests create and delete their own banks and refuse to run against any host other than localhost.

## License

MIT. See [LICENSE](LICENSE).
