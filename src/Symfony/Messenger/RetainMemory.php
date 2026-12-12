<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Symfony\Messenger;

use DateTimeImmutable;
use DateTimeInterface;
use Fedoseev\Hindsight\Uuid;

/**
 * Stores a memory from a Messenger worker, so a memory written while the Hindsight API is unavailable arrives
 * later instead of being lost.
 *
 *     $bus->dispatch(new RetainMemory('user-42', 'Prefers email over phone.', tags: ['user:42']));
 *
 * The message carries an operation ID, so every delivery of it is the same operation for Hindsight, even when an
 * earlier one reached the server and only the answer was lost. It also carries the time it was created as the
 * memory's timestamp, so a memory that waited in the queue is not dated by the moment a worker got to it.
 */
final readonly class RetainMemory
{
    public string $timestamp;

    public string $operationId;

    /**
     * @param  list<string>|null  $tags
     * @param  array<string, string>|null  $metadata
     * @param  string|null  $updateMode  For an existing document: "replace" (the server's default) or "append".
     * @param  DateTimeInterface|string|null  $timestamp  When it happened. Defaults to now.
     * @param  string|null  $operationId  A UUID shared by all messages for the same retain. Defaults to a new one.
     */
    public function __construct(
        public string $bankId,
        public string $content,
        public ?string $context = null,
        public ?string $documentId = null,
        public ?array $tags = null,
        public ?array $metadata = null,
        public ?string $updateMode = null,
        DateTimeInterface|string|null $timestamp = null,
        ?string $operationId = null,
    ) {
        $timestamp ??= new DateTimeImmutable;

        $this->timestamp = is_string($timestamp) ? $timestamp : $timestamp->format(DateTimeInterface::ATOM);
        $this->operationId = $operationId ?? Uuid::v4();
    }
}
