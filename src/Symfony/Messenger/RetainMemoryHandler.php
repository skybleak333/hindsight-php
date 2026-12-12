<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Symfony\Messenger;

use Fedoseev\Hindsight\Exceptions\ApiException;
use Fedoseev\Hindsight\Exceptions\ConnectionException;
use Fedoseev\Hindsight\Exceptions\HindsightException;
use Fedoseev\Hindsight\Hindsight;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Sends a RetainMemory message to Hindsight. HindsightBundle registers it.
 *
 * A refused connection, a timeout, 408, 429 and 5xx are temporary: the exception is thrown as it is, and the
 * transport's retry strategy decides when to try again. Other errors (a wrong API key, a rejected request) go to
 * the failure transport at once, because a retry would not change them.
 *
 * The message is handled once Hindsight has accepted the retain. Fact extraction then runs on the server; find
 * operations that failed there with listOperations(status: 'failed') and run them again with retryOperation().
 */
final readonly class RetainMemoryHandler
{
    /**
     * @param  float  $timeout  Seconds to wait for Hindsight. The work itself runs on the server after it answers.
     */
    public function __construct(
        private Hindsight $client,
        private float $timeout = 10.0,
    ) {}

    public function __invoke(RetainMemory $message): void
    {
        try {
            $this->client->withTimeout($this->timeout)->retain(
                $message->bankId,
                $message->content,
                timestamp: $message->timestamp,
                context: $message->context,
                documentId: $message->documentId,
                metadata: $message->metadata,
                tags: $message->tags,
                updateMode: $message->updateMode,
                async: true,
                operationId: $message->operationId,
            );
        } catch (HindsightException $exception) {
            if (self::isTemporary($exception)) {
                throw $exception;
            }

            throw new UnrecoverableMessageHandlingException($exception->getMessage(), 0, $exception);
        }
    }

    private static function isTemporary(HindsightException $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof ApiException && (in_array($exception->statusCode, [408, 429], true) || $exception->statusCode >= 500));
    }
}
