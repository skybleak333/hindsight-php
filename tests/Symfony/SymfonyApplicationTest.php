<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Symfony;

use Fedoseev\Hindsight\Symfony\Messenger\RetainMemory;
use Fedoseev\Hindsight\Symfony\Webhook\HindsightEvent;
use Fedoseev\Hindsight\Testing\FakeServer;
use Fedoseev\Hindsight\Tests\Symfony\Fixtures\AppKernel;
use Fedoseev\Hindsight\Tests\Symfony\Fixtures\RecordingConsumer;
use Fedoseev\Hindsight\WebhookEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The bundle in a booted application: container, routes and messenger:consume are the framework's own.
 */
final class SymfonyApplicationTest extends TestCase
{
    private const BODY = '{"event_id":"event-1","event":"retain.completed","bank_id":"support","operation_id":"op-1","status":"completed","timestamp":"2026-12-12T14:00:00Z","data":{"document_id":"doc-1"}}';

    private AppKernel $kernel;

    private CommandTester $worker;

    protected function setUp(): void
    {
        $this->kernel = new AppKernel('test', false);
        $this->kernel->boot();
        // Looked up before any request: booting again after one resets the services, and the in-memory queue with them.
        $this->worker = new CommandTester((new Application($this->kernel))->find('messenger:consume'));
    }

    protected function tearDown(): void
    {
        $directory = dirname($this->kernel->getCacheDir());
        $this->kernel->shutdown();
        (new Filesystem)->remove($directory);
        restore_exception_handler();
    }

    public function test_a_memory_waits_in_the_queue_until_a_worker_stores_it(): void
    {
        $this->bus()->dispatch(new RetainMemory('user-42', 'Prefers email.', tags: ['user:42']));
        $this->assertSame([], $this->server()->retained());

        $this->consume(1);

        $this->assertSame('Prefers email.', $this->server()->retained()[0]['item']['content']);
        $this->assertSame(['user:42'], $this->server()->retained()[0]['item']['tags']);
    }

    public function test_an_outage_is_retried_with_the_same_operation(): void
    {
        $this->server()->unavailable(2, 503);
        $message = new RetainMemory('user-42', 'Prefers email.');
        $this->bus()->dispatch($message);

        $this->consume(3);

        $this->assertCount(1, $this->server()->retained());
        $this->assertSame($message->operationId, $this->server()->requests()[0]['body']['operation_id']);
        $this->assertSame([], $this->failed()->getSent());
    }

    public function test_a_wrong_api_key_goes_to_the_failure_transport_without_retries(): void
    {
        $this->server()->unavailable(null, 401);
        $this->bus()->dispatch(new RetainMemory('user-42', 'Prefers email.'));

        $this->consume(1);

        $this->assertCount(1, $this->failed()->getSent());
        $this->assertSame(0, $this->transport('memory')->getMessageCount());
    }

    public function test_a_signed_webhook_reaches_the_consumer(): void
    {
        $this->assertSame(202, $this->deliver(WebhookEvent::sign(self::BODY, 'test-secret'))->getStatusCode());
        $this->consume(1);

        $consumer = $this->service(RecordingConsumer::class);
        $this->assertCount(1, $consumer->events);
        $event = $consumer->events[0];
        $this->assertInstanceOf(HindsightEvent::class, $event);
        $this->assertSame(['retain.completed', 'event-1'], [$event->getName(), $event->getId()]);
        $this->assertSame('doc-1', $event->webhook->data['document_id']);
        $this->assertSame(json_decode(self::BODY, true), $event->getPayload());
    }

    public function test_a_webhook_with_a_wrong_signature_is_refused(): void
    {
        $this->assertSame(406, $this->deliver(WebhookEvent::sign(self::BODY, 'another-secret'))->getStatusCode());
        $this->assertSame(406, $this->deliver('')->getStatusCode());
        $this->assertSame(0, $this->transport('memory')->getMessageCount());
    }

    private function deliver(string $signature): Response
    {
        return $this->kernel->handle(Request::create('/webhook/hindsight', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HINDSIGHT_SIGNATURE_V2' => $signature,
        ], content: self::BODY), HttpKernelInterface::MAIN_REQUEST);
    }

    private function consume(int $messages): void
    {
        // The time limit only ends a test whose message never arrives.
        $this->worker->execute(['receivers' => ['memory'], '--limit' => $messages, '--time-limit' => 5, '--sleep' => '0.01', '--no-reset' => null]);

        $this->assertSame(0, $this->worker->getStatusCode());
    }

    private function server(): FakeServer
    {
        return $this->service(FakeServer::class);
    }

    private function failed(): InMemoryTransport
    {
        return $this->transport('failed');
    }

    private function transport(string $name): InMemoryTransport
    {
        $transport = $this->kernel->getContainer()->get('test.service_container')?->get("messenger.transport.{$name}");
        $this->assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->kernel->getContainer()->get('messenger.default_bus');
        $this->assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->kernel->getContainer()->get($class);
        $this->assertInstanceOf($class, $service);

        return $service;
    }
}
