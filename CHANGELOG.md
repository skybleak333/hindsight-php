# Changelog

All notable changes to this package are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.22.0] - 2026-12-12

### Added

- Store memories through Symfony Messenger. Dispatch `RetainMemory`, or pass the bus to `HindsightMemory` or the `Retain` tool. `HindsightBundle` registers the handler. Every delivery of a message is one operation in Hindsight, temporary failures follow the transport's retry strategy, and others go to the failure transport at once.
- Receive webhooks in Symfony with `HindsightRequestParser` for `symfony/webhook`. Consumers get a `HindsightEvent` with the verified webhook.

## [0.21.0] - 2026-12-12

### Added

- Receive webhooks in Laravel with the `ReceiveWebhook` controller. It checks the signature and dispatches `WebhookReceived` once per event. Repeated deliveries are acknowledged, an event whose listener failed is handled by the next delivery, and several secrets can be valid at a time.
- `WebhookEvent::sign()` builds the signature header, to test your own receiver.

## [0.20.0] - 2026-12-12

### Added

- Read many memories by ID with `getMemories()` (Hindsight 1.3.2+). It sends 100 IDs per request and says which memories are gone, so an application can check stored facts before it quotes them. `Hindsight::fake()` supports it.
- Walk every document of a bank with `eachDocument()`. It fetches pages as the loop runs, in the order the documents were first stored, so the loop may update them. It follows the cursor of Hindsight 1.3.2 and reads older servers by offset.
- `listDocuments()` takes the cursor of the previous page, and other filters such as `tags_match` in `$query`.
- Search mental models with `searchMentalModels()` (Hindsight 1.3.2+) and read what a bank learned between two dates with `getBankStatsSummary()` (1.3.1+).
- `RecallResult::$proofCount` says how many facts back an observation, and `Operation::$startedAt` when a worker picked the operation up (Hindsight 1.3.1+).
- CI runs the integration suite against Hindsight 1.3.2.

## [0.19.2] - 2026-12-10

### Fixed

- Close the multipart body and every locally opened file after a Knowledge Bank upload, including failed requests and response decoding. HTTP request history and retained exceptions no longer keep upload files open and exhaust a worker's file descriptors. Custom HTTP clients should capture multipart bytes during `sendRequest()` if they need a body snapshot.

## [0.19.1] - 2026-12-08

### Fixed

- Wrap failures reading a successful API response in `ConnectionException`, so memory middleware can keep answering and queued retains use the existing retry policy.
- Preserve the HTTP status and API exception type when an error response body cannot be read, including original-file downloads. An unreadable `401` or `403` still fails a queued retain immediately.

## [0.19.0] - 2026-12-08

### Added

- `Hindsight::fake()` supports text Knowledge Bank documents, filtered search, document replacement and queued ingest. Assert the query and filters with `assertKnowledgeSearched()`.
- Stream local PDFs and other source files to Hindsight 1.3 Knowledge Banks with `ingestKnowledgeFiles()`.
- Download an original Knowledge Bank file with `downloadKnowledgeDocument()`. The PSR-7 response exposes the file stream and its headers.
- Save an original Knowledge Bank file with `downloadKnowledgeDocumentToFile()`. The SDK verifies SHA-256 while streaming and replaces the destination only when the bytes match.
- Run the bundled PDF example to upload a manual, cite its matching page and verify the original file after downloading.
- Pass a stored operation UUID to Laravel's `RetainMemory` so independently dispatched jobs for the same event share one async retain.

### Fixed

- Report the installed SDK release in the default `User-Agent` header.

## [0.18.0] - 2026-11-26

### Added

- Manage Hindsight 1.3 knowledge banks and text documents, index Markdown synchronously or in the background, and search source passages by tags and document IDs.

## [0.17.0] - 2026-11-26

### Added

- Register, update and delete bank webhooks, and inspect their delivery history. `WebhookEvent::verify()` checks the timestamped Hindsight signature and returns the verified event ID for deduplication.

## [0.16.0] - 2026-11-23

### Added

- `HindsightMemory` for Symfony AI accepts a recall formatter. Applications can verify source documents, add citations and omit unverified recall before the first model call.

## [0.15.0] - 2026-11-23

### Added

- Laravel AI memory middleware accepts a recall formatter. Applications can filter memories by source and attach citations before the first model call. The formatted context is reused across all steps of the run.

## [0.14.0] - 2026-11-23

### Added

- `Hindsight::fake()` supports `listMemories()` and `deleteBank()`, so applications can test browsing and deleting a user's memories without a server. See [#3](https://github.com/skybleak333/hindsight-php/issues/3).

## [0.13.0] - 2026-11-23

### Added

- `Retain::bank($bank)->queue()` sends facts chosen by Laravel AI SDK agents and Laravel MCP clients to the `RetainMemory` job. A worker retries temporary Hindsight failures with the same operation ID, even if the server accepted the write before the connection dropped. See [#1](https://github.com/skybleak333/hindsight-php/issues/1).

## [0.12.0] - 2026-11-23

### Added

- `php artisan hindsight:recall` shows the memories the Laravel AI middleware would add for a message. It supports the middleware's retrieval budget, token limit, fact types and tag filters. See [#2](https://github.com/skybleak333/hindsight-php/issues/2).

### Changed

- CI also runs the integration suite against Hindsight 1.2.3.

## [0.11.0] - 2026-11-12

### Added

- `Fedoseev\Hindsight\Symfony\HindsightBundle`: registers the client as an autowirable service, configured under `hindsight` (`url`, `api_key`, `timeout`, `headers`, and `http_client` for a PSR-18 client service), with the app's logger.

## [0.10.0] - 2026-11-12

### Added

- Memory tools for [Neuron AI](https://github.com/neuron-core/neuron-ai) agents (4.1 and later): `Fedoseev\Hindsight\Neuron\HindsightToolkit` gives an agent `recall_memory`, `retain_memory` and `reflect_memory` on one bank, with guidelines for the system prompt; the tools are also usable on their own from `Fedoseev\Hindsight\Neuron\Tools`. Same texts and defaults as the Laravel AI SDK tools.

## [0.9.0] - 2026-11-12

### Added

- Memory tools for Symfony AI agents: `Recall` (`recall_memory`), `Retain` (`retain_memory`) and `Reflect` (`reflect_memory`) in `Fedoseev\Hindsight\Symfony\Ai\Tools`, with `#[AsTool]` and described parameters, so the model decides when to recall or store. Same texts and defaults as the Laravel AI SDK tools; Hindsight errors become a tool result and a warning in the logger you pass.

### Changed

- `HindsightMemory` no longer sends `tags_match` when it has no `tags`. The server ignores it without tags, so recalls return the same memories.

## [0.8.0] - 2026-11-12

### Added

- Long-term memory for [Symfony AI](https://github.com/symfony/ai) agents: `Fedoseev\Hindsight\Symfony\Ai\HindsightMemory` is a memory provider that recalls for the user's latest message and an output processor that retains the exchange, including streamed answers, answers after tool calls and answers with reasoning. It takes the bank as a string or a closure, and most options of the Laravel middleware as named arguments (no `document()` or `queue()`). Hindsight errors go to the PSR-3 logger you pass unless `throw` is set. Unit tests run with `symfony/ai-agent` 0.15 and 1.0.0-BETA1, and the integration tests with 0.15 against real Hindsight servers.

## [0.7.0] - 2026-11-11

### Added

- `SearchPages` and `ReadPage` for Laravel AI SDK agents too, in `Fedoseev\Hindsight\Laravel\Ai\Tools`, with the same tag check as the MCP tools.
- `TagsMatch::matches()`: whether tags pass a filter by the server's rules. The fake and both `ReadPage` tools use it.

### Fixed

- The MCP `ReadPage` refused every page when it was given `tags([])`. An empty filter lets everything through, as on the server.

## [0.6.0] - 2026-11-11

### Added

- MCP tools for pages: `SearchPages` (`search_pages`) and `ReadPage` (`read_page`) in `Fedoseev\Hindsight\Laravel\Mcp\Tools`, for Hindsight 1.2.1 and later. A `ReadPage` limited with `tags()` follows Hindsight's tag rules, so a client cannot read a page outside those tags by asking for its id.

## [0.5.0] - 2026-11-11

Tested against Hindsight 1.1.0, 1.2.0 and 1.2.1.

### Added

- The pages API of Hindsight 1.2.1: `getPageTree()`, `createPage()`, `createPageFolder()`, `getPage()`, `searchPages()`, `exportPages()`, `updatePageNode()` and `deletePageNode()`, also on the facade. Requests to these endpoints are checked against the 1.2.1 OpenAPI document, and CI runs the page tree against a real 1.2.1 server (creating a page needs the server's LLM, so pages are covered by the unit tests). `Hindsight::fake()` does not simulate pages; stub them with `respondTo()`.
- `NotFoundException::isMissingBank()`: whether a 404 says that the bank does not exist. `Memory::isMissingBank()` now calls it, and the MCP tools no longer use a class from the Laravel AI SDK integration.

## [0.4.0] - 2026-11-11

Tested against Hindsight 1.1.0, 1.2.0 and 1.2.1, and Laravel MCP 1.0 to 1.2.

### Added

- Memory tools for [Laravel MCP](https://github.com/laravel/mcp) servers: `Recall`, `Retain` and `Reflect` in `Fedoseev\Hindsight\Laravel\Mcp\Tools`. They take the same options as the Laravel AI SDK tools, and `bank()` also takes a closure that picks the bank from the MCP request, for example by user. Arguments are validated, and the tools describe themselves to the client with read-only and non-destructive hints. When Hindsight fails, the client gets an error result; the exception message is shown only in debug mode.

### Changed

- CI also runs the integration suite against Hindsight 1.2.1. Real servers may answer fields the OpenAPI document does not name; the fake still may not.

## [0.3.0] - 2026-11-06

### Added

- A Laravel Boost guideline and the `hindsight-php-agent-memory` agent skill. `php artisan boost:install` offers them under third-party packages (checked with Boost 2.10.4).

### Fixed

- The package can be installed in a new Laravel 13 application: it allows Guzzle 8, which Laravel 13.40 installs by default. Before, Composer refused `fedoseev/hindsight-php` there unless Guzzle was downgraded. CI now runs on Guzzle 8 and keeps a Guzzle 7 job.

## [0.2.0] - 2026-11-06

Tested against Hindsight 1.1.0 and 1.2.0, Laravel 12 and 13, and Laravel AI SDK 1.0 to 1.3.

### Added

- `Hindsight::fake()` and `Fedoseev\Hindsight\Testing\HindsightFake`: an in-memory server for tests, with `assertRetained()`, `assertNotRetained()`, `assertNothingRetained()`, `assertRecalled()`, `assertNotRecalled()` and `assertReflected()`. It follows the server where tests depend on it: a bank nobody wrote to answers 404, tag filters select the same memories, a retain with a document ID replaces the document, an async retain repeated with the same operation ID stores nothing new, and invalid operation IDs, timestamps, tags, metadata values and update modes are rejected with the server's status. `unavailable()` simulates an outage, `respondTo()` stubs other endpoints.
- `RetainMemory` job and `Memory::queue()`: store memories from a queue worker, retried with backoff while the Hindsight API is unavailable (six attempts over about 36 minutes by default; earlier attempts log a warning, only a failure on the last attempt is reported). Every attempt sends the operation ID the job got when it was dispatched, so a retry never stores a memory twice, and the dispatch time as the memory's timestamp. Errors a retry cannot fix fail the job at once and are reported.
- `queue` section in `config/hindsight.php`: connection, queue, tries, backoff and payload encryption.
- Bank aliases: `listBankAliases()`, `addBankAlias()`, `setPrimaryBankAlias()` and `removeBankAlias()`, on the client and the facade.
- `retryOperation()` to queue a failed or cancelled operation again.
- CI also runs the integration suite against Hindsight 1.2.0, and compares the fake with real 1.1.0 and 1.2.0 servers.

### Changed

- `Hindsight` is no longer `final`, so `HindsightFake` can stand in for it. Other subclasses are not supported.

## [0.1.0] - 2026-10-30

First release. Tested against Hindsight 1.1.0, Laravel 12 and 13, and Laravel AI SDK 1.0 to 1.3.

### Added

- Client for the Hindsight HTTP API: retain, retain in batches, recall, reflect, banks, bank configuration, memories, documents, directives, mental models and operations, plus `request()` for any other endpoint.
- `waitForOperation()` for async retains and mental model refreshes.
- Typed responses for retain, recall, reflect and operations; arrays with the API's keys for everything else.
- Exceptions for connection failures, 401/403, 404, 422, other API errors and non-JSON success responses.
- Warnings for parameters the server ignored (the `X-Ignored-Params` header) through any PSR-3 logger.
- Laravel service provider, config, facade and `hindsight:status` command.
- `Memory` middleware for Laravel AI SDK agents: recalls relevant memories before the first step, retains the exchange after the final step.
- `Recall`, `Retain` and `Reflect` tools for Laravel AI SDK agents.
- `withTimeout()` for a copy of the client with a shorter timeout. The middleware and tools use short timeouts by default, so a hung server does not hold up an agent for two minutes.
- `ConfigurationException` for a malformed URL, thrown when the client is created.

[Unreleased]: https://github.com/skybleak333/hindsight-php/compare/v0.22.0...HEAD
[0.22.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.22.0
[0.21.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.21.0
[0.20.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.20.0
[0.19.2]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.19.2
[0.19.1]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.19.1
[0.19.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.19.0
[0.18.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.18.0
[0.17.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.17.0
[0.16.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.16.0
[0.15.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.15.0
[0.14.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.14.0
[0.13.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.13.0
[0.12.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.12.0
[0.11.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.11.0
[0.10.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.10.0
[0.9.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.9.0
[0.8.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.8.0
[0.7.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.7.0
[0.6.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.6.0
[0.5.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.5.0
[0.4.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.4.0
[0.3.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.3.0
[0.2.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.2.0
[0.1.0]: https://github.com/skybleak333/hindsight-php/releases/tag/v0.1.0
