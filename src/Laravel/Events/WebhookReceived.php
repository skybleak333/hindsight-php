<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Laravel\Events;

use Fedoseev\Hindsight\WebhookEvent;

/**
 * Hindsight delivered a webhook and its signature is valid.
 *
 * Dispatched once per webhook event. When a listener throws, Hindsight delivers the event again later and every
 * listener runs again, so put slow or fallible work in a queued listener.
 */
final readonly class WebhookReceived
{
    public function __construct(public WebhookEvent $webhook) {}
}
