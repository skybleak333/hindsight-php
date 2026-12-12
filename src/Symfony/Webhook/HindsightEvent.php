<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Symfony\Webhook;

use Fedoseev\Hindsight\WebhookEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * A verified Hindsight webhook. Its name is the event type, such as "retain.completed". Its ID stays the same when
 * Hindsight delivers the event again.
 */
final class HindsightEvent extends RemoteEvent
{
    public function __construct(public readonly WebhookEvent $webhook)
    {
        parent::__construct($webhook->type, $webhook->eventId, [
            'event_id' => $webhook->eventId,
            'event' => $webhook->type,
            'bank_id' => $webhook->bankId,
            'operation_id' => $webhook->operationId,
            'status' => $webhook->status,
            'timestamp' => $webhook->timestamp,
            'data' => $webhook->data,
        ]);
    }
}
