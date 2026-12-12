<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Laravel;

use Fedoseev\Hindsight\Exceptions\ConfigurationException;
use Fedoseev\Hindsight\Laravel\Events\WebhookReceived;
use Fedoseev\Hindsight\Laravel\Http\ReceiveWebhook;
use Fedoseev\Hindsight\WebhookEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use RuntimeException;

final class ReceiveWebhookTest extends TestCase
{
    private const BODY = '{"event_id":"event-1","event":"retain.completed","bank_id":"support","operation_id":"op-1","status":"completed","timestamp":"2026-12-12T14:00:00Z","data":{"document_id":"doc-1"}}';

    /** @var list<WebhookEvent> */
    private array $received = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['hindsight.webhooks.secret' => 'test-secret', 'cache.default' => 'array']);
        Route::post('webhooks/hindsight', ReceiveWebhook::class);
        Event::listen(function (WebhookReceived $event): void {
            $this->received[] = $event->webhook;
        });
    }

    public function test_a_signed_delivery_becomes_an_application_event(): void
    {
        $this->deliver()->assertNoContent();

        $this->assertCount(1, $this->received);
        $this->assertSame('retain.completed', $this->received[0]->type);
        $this->assertSame('support', $this->received[0]->bankId);
        $this->assertSame(['document_id' => 'doc-1'], $this->received[0]->data);
    }

    public function test_a_repeated_delivery_is_acknowledged_but_handled_once(): void
    {
        $this->deliver()->assertNoContent();
        $this->deliver(signature: WebhookEvent::sign(self::BODY, 'test-secret', time() + 5))->assertNoContent();
        $this->deliver(str_replace('event-1', 'event-2', self::BODY))->assertNoContent();

        $this->assertSame(['event-1', 'event-2'], array_map(fn (WebhookEvent $event): string => $event->eventId, $this->received));
    }

    public function test_an_event_whose_listener_failed_is_handled_by_the_next_delivery(): void
    {
        $attempts = 0;
        Event::listen(function (WebhookReceived $event) use (&$attempts): void {
            if (++$attempts === 1) {
                throw new RuntimeException('The database went away.');
            }
        });

        $this->deliver()->assertServerError();
        $this->deliver()->assertNoContent();
        $this->deliver()->assertNoContent();

        $this->assertSame(2, $attempts);
    }

    public function test_a_delivery_is_asked_for_again_while_another_one_is_handled(): void
    {
        // What a process that died inside a listener leaves behind.
        $this->assertTrue(Cache::lock('hindsight:webhook:event-1:lock', 300)->get());

        $this->deliver()->assertConflict();
        $this->assertSame([], $this->received);

        // Hindsight retries after 5 seconds, then after 5 minutes. The lock is over by then.
        $this->travel(305)->seconds();
        $this->deliver()->assertNoContent();
        $this->assertCount(1, $this->received);
    }

    public function test_a_delivery_with_a_wrong_signature_is_refused(): void
    {
        $this->deliver(signature: WebhookEvent::sign(self::BODY, 'another-secret'))->assertUnauthorized();
        $this->deliver(signature: WebhookEvent::sign(self::BODY, 'test-secret', time() - 301))->assertUnauthorized();
        $this->deliver(signature: '')->assertUnauthorized();

        $this->assertSame([], $this->received);
    }

    public function test_several_secrets_can_be_valid_while_one_is_replaced(): void
    {
        config(['hindsight.webhooks.secret' => ['new-secret', 'test-secret']]);

        $this->deliver()->assertNoContent();
        $this->deliver(str_replace('event-1', 'event-2', self::BODY), secret: 'new-secret')->assertNoContent();
        $this->deliver(str_replace('event-1', 'event-3', self::BODY), secret: 'old-secret')->assertUnauthorized();

        $this->assertCount(2, $this->received);
    }

    public function test_a_missing_secret_is_a_configuration_error(): void
    {
        config(['hindsight.webhooks.secret' => null]);

        $this->expectException(ConfigurationException::class);
        $this->withoutExceptionHandling()->deliver();
    }

    public function test_the_event_survives_a_trip_through_the_queue(): void
    {
        $event = new WebhookReceived(WebhookEvent::verify(self::BODY, WebhookEvent::sign(self::BODY, 'test-secret'), 'test-secret'));

        $this->assertEquals($event, unserialize(serialize($event)));
    }

    /**
     * @return TestResponse<\Illuminate\Http\Response>
     */
    private function deliver(string $body = self::BODY, ?string $signature = null, string $secret = 'test-secret'): TestResponse
    {
        return $this->call('POST', 'webhooks/hindsight', content: $body, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HINDSIGHT_SIGNATURE_V2' => $signature ?? WebhookEvent::sign($body, $secret),
        ]);
    }
}
