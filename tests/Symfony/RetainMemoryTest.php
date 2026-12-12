<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Symfony;

use DateTimeImmutable;
use Fedoseev\Hindsight\Exceptions\ApiException;
use Fedoseev\Hindsight\Exceptions\AuthenticationException;
use Fedoseev\Hindsight\Exceptions\ConfigurationException;
use Fedoseev\Hindsight\Exceptions\ConnectionException;
use Fedoseev\Hindsight\Exceptions\QueueDispatchException;
use Fedoseev\Hindsight\Hindsight;
use Fedoseev\Hindsight\Symfony\Ai\HindsightMemory;
use Fedoseev\Hindsight\Symfony\Ai\Tools\Retain;
use Fedoseev\Hindsight\Symfony\Messenger\RetainMemory;
use Fedoseev\Hindsight\Symfony\Messenger\RetainMemoryHandler;
use Fedoseev\Hindsight\Testing\FakeServer;
use Fedoseev\Hindsight\Tests\Support\ArrayLogger;
use GuzzleHttp\Exception\ConnectException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class RetainMemoryTest extends TestCase
{
    private FakeServer $server;

    private Hindsight $client;

    protected function setUp(): void
    {
        $this->server = new FakeServer;
        $this->client = new Hindsight('http://hindsight.test', httpClient: $this->server);
    }

    public function test_the_handler_sends_everything_the_message_carries(): void
    {
        $message = new RetainMemory(
            'user-42',
            'Upgraded to the Pro plan.',
            context: 'billing',
            documentId: 'billing-history',
            tags: ['user:42'],
            metadata: ['source' => 'crm'],
            updateMode: 'append',
            timestamp: new DateTimeImmutable('2026-12-12 10:00:00 UTC'),
            operationId: '0b6f1a52-4f0b-4b53-9a59-6a0a8c4c2f10',
        );

        (new RetainMemoryHandler($this->client))($message);

        $this->assertEquals([
            'items' => [[
                'content' => 'Upgraded to the Pro plan.',
                'timestamp' => '2026-12-12T10:00:00+00:00',
                'context' => 'billing',
                'document_id' => 'billing-history',
                'metadata' => ['source' => 'crm'],
                'tags' => ['user:42'],
                'update_mode' => 'append',
            ]],
            'async' => true,
            'operation_id' => '0b6f1a52-4f0b-4b53-9a59-6a0a8c4c2f10',
        ], $this->server->requests()[0]['body']);
    }

    /**
     * @param  SerializerInterface  $serializer  Messenger's default, and the JSON one.
     */
    #[DataProvider('serializers')]
    public function test_the_message_keeps_its_operation_and_time_in_the_queue(SerializerInterface $serializer): void
    {
        $message = new RetainMemory('user-42', 'Prefers email.', tags: ['user:42'], metadata: ['source' => 'crm']);

        $received = $serializer->decode($serializer->encode(new Envelope($message)))->getMessage();

        $this->assertEquals($message, $received);
    }

    /** @return iterable<string, array{SerializerInterface}> */
    public static function serializers(): iterable
    {
        yield 'PHP' => [new PhpSerializer];
        yield 'JSON' => [Serializer::create()];
    }

    public function test_two_messages_with_the_same_text_are_two_memories(): void
    {
        $this->assertNotSame((new RetainMemory('b', 'Same'))->operationId, (new RetainMemory('b', 'Same'))->operationId);
    }

    public function test_a_message_handled_again_after_a_lost_answer_stores_one_memory(): void
    {
        $handler = new RetainMemoryHandler(new Hindsight('http://hindsight.test', httpClient: new class($this->server) implements ClientInterface
        {
            private bool $lost = false;

            public function __construct(private readonly FakeServer $server) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $response = $this->server->sendRequest($request);

                if (! $this->lost) {
                    $this->lost = true;

                    throw new ConnectException('Connection reset by peer', $request);
                }

                return $response;
            }
        }));
        $message = new RetainMemory('user-42', 'Prefers email.');

        try {
            $handler($message);
            $this->fail('The lost answer must reach Messenger, so that it tries again.');
        } catch (ConnectionException) {
        }

        $handler($message);

        $this->assertCount(1, $this->server->retained());
    }

    /**
     * @param  class-string<\Throwable>  $expected
     */
    #[DataProvider('failures')]
    public function test_only_temporary_failures_are_left_to_the_retry_strategy(?int $status, string $expected): void
    {
        $this->server->unavailable(null, $status);

        try {
            (new RetainMemoryHandler($this->client))(new RetainMemory('user-42', 'Prefers email.'));
            $this->fail('Expected the failure to reach Messenger.');
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($expected, $exception);
        }
    }

    /** @return iterable<string, array{?int, class-string<\Throwable>}> */
    public static function failures(): iterable
    {
        yield 'refused connection' => [null, ConnectionException::class];
        yield 'request timeout' => [408, ApiException::class];
        yield 'rate limit' => [429, ApiException::class];
        yield 'outage' => [503, ApiException::class];
        yield 'wrong API key' => [401, UnrecoverableMessageHandlingException::class];
        yield 'rejected request' => [422, UnrecoverableMessageHandlingException::class];
    }

    public function test_an_unrecoverable_failure_keeps_the_original_exception(): void
    {
        $this->server->unavailable(null, 401);

        try {
            (new RetainMemoryHandler($this->client))(new RetainMemory('user-42', 'Prefers email.'));
            $this->fail('Expected an exception.');
        } catch (UnrecoverableMessageHandlingException $exception) {
            $this->assertInstanceOf(AuthenticationException::class, $exception->getPrevious());
        }
    }

    public function test_an_agent_queues_the_exchange_instead_of_sending_it(): void
    {
        $bus = new RecordingBus;
        $memory = new HindsightMemory($this->client, 'user-42', tags: ['user:42'], recall: false, bus: $bus);

        $this->agent($memory)->call(new MessageBag(Message::ofUser('When does my plan renew?')))->getContent();

        $this->assertSame([], $this->server->requests());
        $this->assertCount(1, $bus->messages);
        $this->assertSame('user-42', $bus->messages[0]->bankId);
        $this->assertSame("USER: When does my plan renew?\nASSISTANT: It renews on the 1st.", $bus->messages[0]->content);
        $this->assertSame(HindsightMemory::DEFAULT_CONTEXT, $bus->messages[0]->context);
        $this->assertSame(['user:42'], $bus->messages[0]->tags);
    }

    public function test_a_queue_that_is_down_does_not_stop_the_agent(): void
    {
        $bus = new RecordingBus(new TransportException('Redis went away.'));
        $logger = new ArrayLogger;

        $answer = $this->agent(new HindsightMemory($this->client, 'user-42', recall: false, logger: $logger, bus: $bus))
            ->call(new MessageBag(Message::ofUser('Hi')))->getContent();

        $this->assertSame('It renews on the 1st.', $answer);
        $this->assertCount(1, $logger->records);

        $this->expectException(QueueDispatchException::class);
        $this->agent(new HindsightMemory($this->client, 'user-42', recall: false, throw: true, bus: $bus))->call(new MessageBag(Message::ofUser('Hi')))->getContent();
    }

    public function test_the_retain_tool_can_queue_too(): void
    {
        $bus = new RecordingBus;

        $this->assertSame('Memory accepted for storage.', (new Retain($this->client, 'user-42', ['user:42'], bus: $bus))('Prefers email.', 'chat'));
        $this->assertSame(['user-42', 'Prefers email.', 'chat', ['user:42']], [$bus->messages[0]->bankId, $bus->messages[0]->content, $bus->messages[0]->context, $bus->messages[0]->tags]);

        $answer = (new Retain($this->client, 'user-42', bus: new RecordingBus(new TransportException('Redis went away.'))))('Prefers email.');
        $this->assertStringStartsWith('Memory is unavailable: ', $answer);
    }

    public function test_a_queued_retain_cannot_wait_for_the_facts(): void
    {
        $this->expectException(ConfigurationException::class);

        new HindsightMemory($this->client, 'user-42', async: false, bus: new RecordingBus);
    }

    private function agent(HindsightMemory $memory): Agent
    {
        return new Agent(MockPlatformFactory::createPlatform('It renews on the 1st.'), 'gpt-test', [], [$memory]);
    }
}

final class RecordingBus implements MessageBusInterface
{
    /** @var list<RetainMemory> */
    public array $messages = [];

    public function __construct(private readonly ?\Throwable $failure = null) {}

    /**
     * @param  array<StampInterface>  $stamps
     */
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        if ($message instanceof RetainMemory) {
            $this->messages[] = $message;
        }

        return new Envelope($message);
    }
}
