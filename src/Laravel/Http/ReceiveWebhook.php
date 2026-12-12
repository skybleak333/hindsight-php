<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Laravel\Http;

use Fedoseev\Hindsight\Exceptions\ConfigurationException;
use Fedoseev\Hindsight\Exceptions\InvalidWebhookException;
use Fedoseev\Hindsight\Laravel\Events\WebhookReceived;
use Fedoseev\Hindsight\WebhookEvent;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives Hindsight webhooks: checks the signature and dispatches WebhookReceived once per event.
 *
 *     Route::post('webhooks/hindsight', ReceiveWebhook::class);
 *
 * Anything but a 2xx answer makes Hindsight deliver the event again, after 5 seconds, 5 minutes, 30 minutes,
 * 2 hours and 5 hours.
 */
final readonly class ReceiveWebhook
{
    /** Longer than Hindsight keeps retrying a delivery. */
    private const REMEMBER_SECONDS = 86_400;

    /** Over before the second retry, so an event whose handler died with the process is not lost. */
    private const LOCK_SECONDS = 300;

    public function __construct(
        private Repository $config,
        private Factory $cache,
        private Dispatcher $events,
    ) {}

    public function __invoke(Request $request): Response
    {
        try {
            $webhook = $this->verify($request);
        } catch (InvalidWebhookException $exception) {
            return new Response($exception->getMessage(), 401);
        }

        $store = $this->config->get('hindsight.webhooks.cache');
        $cache = $this->cache->store(is_string($store) && $store !== '' ? $store : null);
        $locks = $cache->getStore();

        if (! $locks instanceof LockProvider) {
            throw new ConfigurationException('Hindsight webhooks need a cache store that supports locks. Set hindsight.webhooks.cache to one.');
        }

        $handled = 'hindsight:webhook:'.$webhook->eventId;
        $lock = $locks->lock($handled.':lock', self::LOCK_SECONDS);

        if (! $lock->get()) {
            // Another delivery of this event is being handled. It may still fail, so ask for this one again.
            return new Response('This event is being handled.', 409);
        }

        try {
            if (! $cache->has($handled)) {
                $this->events->dispatch(new WebhookReceived($webhook));
                $cache->put($handled, true, self::REMEMBER_SECONDS);
            }
        } finally {
            $lock->release();
        }

        return new Response(status: 204);
    }

    private function verify(Request $request): WebhookEvent
    {
        $secrets = array_filter((array) $this->config->get('hindsight.webhooks.secret'), static fn (mixed $secret): bool => is_string($secret) && $secret !== '');

        if ($secrets === []) {
            throw new ConfigurationException('Set HINDSIGHT_WEBHOOK_SECRET to the secret the webhook was created with.');
        }

        $signature = $request->headers->get('X-Hindsight-Signature-V2') ?? '';
        $failure = new InvalidWebhookException('Invalid Hindsight webhook signature header.');

        foreach ($secrets as $secret) {
            try {
                return WebhookEvent::verify($request->getContent(), $signature, $secret);
            } catch (InvalidWebhookException $exception) {
                $failure = $exception;
            }
        }

        throw $failure;
    }
}
