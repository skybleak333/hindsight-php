<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Laravel;

use Closure;
use Fedoseev\Hindsight\Budget;
use Fedoseev\Hindsight\Exceptions\ConnectionException;
use Fedoseev\Hindsight\Exceptions\NotFoundException;
use Fedoseev\Hindsight\Laravel\Ai\Memory;
use Fedoseev\Hindsight\Responses\RecallResponse;
use Fedoseev\Hindsight\Tests\Laravel\Fixtures\SupportAgent;
use Fedoseev\Hindsight\Tests\Support\FailingResponseBody;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolCall;
use RuntimeException;

final class MemoryMiddlewareTest extends TestCase
{
    /** @var list<string|null> Instructions as each step sent them to the model. */
    private array $instructions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeHindsight();
    }

    public function test_it_adds_relevant_memories_to_the_instructions_of_the_first_step(): void
    {
        SupportAgent::fake(['Your plan renews on 1 December.']);
        $this->queueRecall([
            ['id' => 'f1', 'text' => 'Alice is on the Pro plan', 'occurred_start' => '2026-09-01T00:00:00Z'],
            ['id' => 'f2', 'text' => 'Alice prefers short answers'],
        ]);
        $this->queueRetain();

        $response = $this->agent(Memory::bank('b'))->prompt('When does my plan renew?');

        $this->assertSame('Your plan renews on 1 December.', $response->text);
        $this->assertSame(['POST /v1/default/banks/b/memories/recall', 'POST /v1/default/banks/b/memories'], $this->sentPaths());
        $this->assertSame(['query' => 'When does my plan renew?', 'budget' => 'low', 'max_tokens' => 1024], $this->sentJson(0));
        $this->assertSame([
            "You are a support agent.\n\n".
            "# Relevant Memories\n".
            "The following information from long-term memory may be relevant:\n\n".
            "- Alice is on the Pro plan (2026-09-01)\n".
            '- Alice prefers short answers',
        ], $this->instructions);
    }

    public function test_it_leaves_the_instructions_alone_when_nothing_is_found(): void
    {
        SupportAgent::fake(['Hello!']);
        $this->queueRecall([]);
        $this->queueRetain();

        $this->agent(Memory::bank('b'))->prompt('Hi');

        $this->assertSame(['You are a support agent.'], $this->instructions);
    }

    public function test_it_formats_recall_once_and_passes_only_its_result_to_every_step(): void
    {
        SupportAgent::fake([new ToolCall('call_1', 'lookup_invoice', []), 'Invoice 7 is paid.']);
        $this->queueRecall([
            ['id' => 'f1', 'text' => 'Old policy: 30 days', 'document_id' => 'policy-v1'],
            ['id' => 'f2', 'text' => 'Current policy: 14 days', 'document_id' => 'policy-v2'],
        ]);

        $calls = 0;
        $memory = Memory::bank('b')->withoutRetain()->formatRecallUsing(function (RecallResponse $recall) use (&$calls): string {
            $calls++;
            $this->assertSame(['policy-v1', 'policy-v2'], array_column($recall->results, 'documentId'));

            return '- '.$recall->results[1]->text.' [policy-v2]';
        });

        $this->agent($memory, tools: [new Fixtures\LookupInvoice])->prompt('Is invoice 7 paid?');

        $this->assertSame(1, $calls);
        $this->assertSame(['POST /v1/default/banks/b/memories/recall'], $this->sentPaths());
        $this->assertCount(2, $this->instructions);
        $this->assertSame($this->instructions[0], $this->instructions[1]);
        $this->assertStringContainsString('- Current policy: 14 days [policy-v2]', $this->instructions[0] ?? '');
        $this->assertStringNotContainsString('Old policy', $this->instructions[0] ?? '');
    }

    public function test_a_formatter_can_omit_all_recalled_content(): void
    {
        SupportAgent::fake(['Hello!']);
        $this->queueRecall([['id' => 'f1', 'text' => 'This fact is out of scope']]);

        $memory = Memory::bank('b')->withoutRetain()->formatRecallUsing(static fn (RecallResponse $recall): ?string => null);
        $this->agent($memory)->prompt('Hi');

        $this->assertSame(['You are a support agent.'], $this->instructions);
    }

    public function test_the_agent_stops_before_generation_when_the_formatter_fails(): void
    {
        SupportAgent::fake(['Hello!']);
        $this->queueRecall([['id' => 'f1', 'text' => 'Unverified policy']]);

        $memory = Memory::bank('b')->formatRecallUsing(static fn (RecallResponse $recall): string => throw new RuntimeException('Policy catalog unavailable.'));

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Policy catalog unavailable.');
            $this->agent($memory)->prompt('Hi');
        } finally {
            $this->assertSame([], $this->instructions);
            $this->assertSame(['POST /v1/default/banks/b/memories/recall'], $this->sentPaths());
        }
    }

    public function test_it_retains_the_exchange_after_the_answer(): void
    {
        SupportAgent::fake(['Your plan renews on 1 December.']);
        $this->queueRecall([]);
        $this->queueRetain();

        $this->agent(Memory::bank('b'))->prompt('When does my plan renew?');

        $this->assertSame([
            'items' => [[
                'content' => "USER: When does my plan renew?\nASSISTANT: Your plan renews on 1 December.",
                'context' => 'Conversation between a user and an AI assistant',
            ]],
            'async' => true,
        ], $this->sentJson(1));
    }

    public function test_a_run_with_tool_calls_recalls_once_and_retains_the_final_answer(): void
    {
        SupportAgent::fake([
            new ToolCall('call_1', 'lookup_invoice', []),
            'Invoice 7 is paid.',
        ]);
        $this->queueRecall([['id' => 'f1', 'text' => 'Alice pays by card']]);
        $this->queueRetain();

        $this->agent(Memory::bank('b'), tools: [new Fixtures\LookupInvoice])->prompt('Is invoice 7 paid?');

        $this->assertSame(['POST /v1/default/banks/b/memories/recall', 'POST /v1/default/banks/b/memories'], $this->sentPaths());
        $this->assertCount(2, $this->instructions);
        $this->assertSame($this->instructions[0], $this->instructions[1], 'Later steps keep the memories of the first.');
        $this->assertSame("USER: Is invoice 7 paid?\nASSISTANT: Invoice 7 is paid.", $this->sentJson(1)['items'][0]['content']);
    }

    public function test_tags_scope_recall_and_label_retained_memories(): void
    {
        SupportAgent::fake(['Done.']);
        $this->queueRecall([]);
        $this->queueRetain();

        $this->agent(Memory::bank('b')->tags(['user:42'], 'any_strict')->recallBudget(Budget::Mid, maxTokens: 2048))->prompt('Hi');

        $this->assertSame(['query' => 'Hi', 'budget' => 'mid', 'max_tokens' => 2048, 'tags' => ['user:42'], 'tags_match' => 'any_strict'], $this->sentJson(0));
        $this->assertSame(['user:42'], $this->sentJson(1)['items'][0]['tags']);
    }

    public function test_a_conversation_document_is_appended_to(): void
    {
        SupportAgent::fake(['Done.']);
        $this->queueRecall([]);
        $this->queueRetain();

        $this->agent(Memory::bank('b')->document('conversation-9')->context('Support chat'))->prompt('Hi');

        $item = $this->sentJson(1)['items'][0];
        $this->assertSame('conversation-9', $item['document_id']);
        $this->assertSame('append', $item['update_mode']);
        $this->assertSame('Support chat', $item['context']);
    }

    public function test_recall_and_retain_can_be_switched_off(): void
    {
        SupportAgent::fake(['One.', 'Two.']);
        $this->queueRetain();
        $this->queueRecall([]);

        $this->agent(Memory::bank('b')->withoutRecall())->prompt('First');
        $this->agent(Memory::bank('b')->withoutRetain())->prompt('Second');

        $this->assertSame(['POST /v1/default/banks/b/memories', 'POST /v1/default/banks/b/memories/recall'], $this->sentPaths());
    }

    public function test_sync_retain_waits_for_the_server(): void
    {
        SupportAgent::fake(['Done.']);
        $this->queueRetain(async: false);

        $this->agent(Memory::bank('b')->withoutRecall()->retainSynchronously())->prompt('Hi');

        $this->assertFalse($this->sentJson(0)['async']);
    }

    public function test_the_agent_still_answers_when_hindsight_is_down(): void
    {
        Exceptions::fake();
        SupportAgent::fake(['I can still help.']);
        $down = new ConnectException('Connection refused', new Request('POST', 'http://hindsight.test'));
        $this->http->fail($down)->fail($down);

        $response = $this->agent(Memory::bank('b'))->prompt('Hi');

        $this->assertSame('I can still help.', $response->text);
        $this->assertSame(['You are a support agent.'], $this->instructions);
        Exceptions::assertReported(ConnectionException::class);
        Exceptions::assertReportedCount(2);
    }

    public function test_the_agent_still_answers_when_reading_the_recall_response_fails(): void
    {
        Exceptions::fake();
        SupportAgent::fake(['I can still help.']);
        $this->http->respond(new Response(200, [], new FailingResponseBody(new RuntimeException('Unable to read from stream'))));

        $response = $this->agent(Memory::bank('b')->withoutRetain())->prompt('Hi');

        $this->assertSame('I can still help.', $response->text);
        $this->assertSame(['You are a support agent.'], $this->instructions);
        Exceptions::assertReported(ConnectionException::class);
        Exceptions::assertReportedCount(1);
    }

    public function test_a_new_user_without_a_bank_is_not_an_error(): void
    {
        // Hindsight answers reads of a bank nobody wrote to with 404; the first retain creates it.
        Exceptions::fake();
        SupportAgent::fake(['Welcome!']);
        $this->http->json(['detail' => "Bank 'user-7' not found"], 404);
        $this->queueRetain('user-7');

        $this->agent(Memory::bank('user-7')->throwOnError())->prompt('Hi, I am new here');

        Exceptions::assertNothingReported();
        $this->assertSame(['You are a support agent.'], $this->instructions);
        $this->assertSame(['POST /v1/default/banks/user-7/memories/recall', 'POST /v1/default/banks/user-7/memories'], $this->sentPaths());
    }

    public function test_a_bank_id_that_appears_in_the_generic_message_is_not_mistaken_for_a_missing_bank(): void
    {
        // "Hindsight API error 404: Not Found" contains "404" and "Not"; only the server's detail counts.
        Exceptions::fake();
        SupportAgent::fake(['Hi.']);
        $this->http->json(['detail' => 'Not Found'], 404);
        $this->queueRetain('404');

        $this->agent(Memory::bank('404'))->prompt('Hi');

        Exceptions::assertReported(NotFoundException::class);
    }

    public function test_a_404_from_somewhere_else_is_still_reported(): void
    {
        // e.g. HINDSIGHT_URL points at the wrong service, which answers FastAPI's generic 404.
        Exceptions::fake();
        SupportAgent::fake(['Hi.']);
        $this->http->json(['detail' => 'Not Found'], 404);
        $this->queueRetain('user-7');

        $this->agent(Memory::bank('user-7'))->prompt('Hi');

        Exceptions::assertReported(NotFoundException::class);
    }

    public function test_errors_can_be_thrown_instead(): void
    {
        SupportAgent::fake(['unused']);
        $this->http->fail(new ConnectException('Connection refused', new Request('POST', 'http://hindsight.test')));

        $this->expectException(ConnectionException::class);

        $this->agent(Memory::bank('b')->throwOnError())->prompt('Hi');
    }

    public function test_streamed_answers_are_retained_once_the_stream_is_read(): void
    {
        SupportAgent::fake(['Streaming works fine.']);
        $this->queueRecall([]);
        $this->queueRetain();

        $stream = $this->agent(Memory::bank('b'))->stream('Does streaming work?');

        foreach ($stream as $event) {
            // Read the whole stream, as a controller returning it would.
        }

        $this->assertSame("USER: Does streaming work?\nASSISTANT: Streaming works fine.", $this->sentJson(1)['items'][0]['content']);
    }

    /**
     * @param  list<mixed>  $tools
     */
    private function agent(Memory $memory, array $tools = []): SupportAgent
    {
        $capture = function (PendingStep $step, Closure $next): mixed {
            $this->instructions[] = $step->instructions;

            return $next($step);
        };

        return new SupportAgent([$memory, $capture], $tools);
    }
}
