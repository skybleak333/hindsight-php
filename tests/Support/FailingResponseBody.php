<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Support;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** A response whose headers arrived before reading its body failed. */
final class FailingResponseBody implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    public function __construct(private readonly RuntimeException $failure)
    {
        $this->stream = Utils::streamFor('');
    }

    public function getContents(): string
    {
        throw $this->failure;
    }
}
