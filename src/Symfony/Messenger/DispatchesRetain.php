<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Symfony\Messenger;

use Fedoseev\Hindsight\Exceptions\ConfigurationException;
use Fedoseev\Hindsight\Exceptions\QueueDispatchException;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * @internal
 */
trait DispatchesRetain
{
    private static function assertQueueable(?MessageBusInterface $bus, bool $async): void
    {
        if ($bus !== null && ! $async) {
            throw new ConfigurationException('A retain sent through Messenger is always async: pass either a bus or async: false.');
        }
    }

    /**
     * @throws QueueDispatchException when the message could not be sent, so callers handle it like a failed retain.
     */
    private static function dispatchRetain(MessageBusInterface $bus, RetainMemory $message): void
    {
        try {
            $bus->dispatch($message);
        } catch (Throwable $exception) {
            throw new QueueDispatchException("The memory could not be queued: {$exception->getMessage()}", previous: $exception);
        }
    }
}
