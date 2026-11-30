<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Tests\Unit;

use Fedoseev\Hindsight\Exceptions\DocumentDownloadException;
use Fedoseev\Hindsight\Exceptions\NotFoundException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use RuntimeException;

final class VerifiedKnowledgeDownloadTest extends ClientTestCase
{
    protected bool $checkContract = false;

    private string $directory;

    private string $destination;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/hindsight-download-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->destination = $this->directory.'/approved manual.pdf';
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->directory) as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function test_it_keeps_the_previous_file_visible_until_a_non_seekable_stream_is_verified(): void
    {
        file_put_contents($this->destination, 'previous copy');
        $contents = str_repeat("source bytes\x00\xff", 5000);
        $stream = new NoSeekStream(Utils::streamFor($contents));
        $reads = 0;
        $body = FnStream::decorate($stream, [
            'read' => function (int $length) use ($stream, &$reads): string {
                $this->assertLessThanOrEqual(8192, $length);
                $this->assertSame('previous copy', file_get_contents($this->destination));
                $reads++;

                return $stream->read($length);
            },
        ]);
        $this->http->respond(new Response(200, [], $body));

        $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'atlas manual', $this->destination, strtoupper(hash('sha256', $contents)));

        $this->assertSent('GET', '/v1/default/knowledge-banks/manuals/documents/atlas%20manual/file');
        $this->assertGreaterThan(1, $reads);
        $this->assertFalse($stream->isReadable());
        $this->assertSame($contents, file_get_contents($this->destination));
        $this->assertDirectoryContainsOnlyDestination();
    }

    public function test_it_discards_a_different_version_and_can_retry_the_same_destination(): void
    {
        file_put_contents($this->destination, 'previous copy');
        $body = Utils::streamFor('different version');
        $this->http->respond(new Response(200, [], $body));

        try {
            $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'atlas', $this->destination, hash('sha256', 'approved'));
            $this->fail('Expected the mismatched file to be rejected.');
        } catch (DocumentDownloadException $error) {
            $this->assertStringContainsString('SHA-256 mismatch', $error->getMessage());
        }
        $this->assertSame('previous copy', file_get_contents($this->destination));
        $this->assertFalse($body->isReadable());
        $this->assertDirectoryContainsOnlyDestination();

        $this->http->respond(new Response(200, [], 'approved'));
        $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'atlas', $this->destination, hash('sha256', 'approved'));
        $this->assertSame('approved', file_get_contents($this->destination));
        $this->assertDirectoryContainsOnlyDestination();
    }

    public function test_it_discards_a_partial_stream_after_a_read_error(): void
    {
        $stream = Utils::streamFor(str_repeat('a', 20000));
        $body = FnStream::decorate($stream, [
            'read' => static function (int $length) use ($stream): string {
                if ($stream->tell() > 0) {
                    throw new RuntimeException('Connection dropped.');
                }

                return $stream->read($length);
            },
        ]);
        $this->http->respond(new Response(200, [], $body));

        try {
            $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'atlas', $this->destination, hash('sha256', str_repeat('a', 20000)));
            $this->fail('Expected the stream error to be reported.');
        } catch (DocumentDownloadException $error) {
            $this->assertSame('Could not read the original document stream.', $error->getMessage());
            $this->assertSame('Connection dropped.', $error->getPrevious()?->getMessage());
        }
        $this->assertFalse($stream->isReadable());
        $this->assertSame(['.', '..'], scandir($this->directory));
    }

    public function test_an_empty_read_before_eof_is_treated_as_a_failed_download(): void
    {
        $stream = Utils::streamFor('unread bytes');
        $body = FnStream::decorate($stream, ['read' => static fn (int $length): string => '']);
        $this->http->respond(new Response(200, [], $body));

        $this->expectException(DocumentDownloadException::class);
        $this->expectExceptionMessage('The original document stream stopped before EOF.');
        try {
            $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'atlas', $this->destination, hash('sha256', ''));
        } finally {
            $this->assertFalse($stream->isReadable());
            $this->assertSame(['.', '..'], scandir($this->directory));
        }
    }

    public function test_it_rejects_partial_content_even_when_the_supplied_digest_matches(): void
    {
        $this->http->respond(new Response(206, [], 'partial'));

        $this->expectException(DocumentDownloadException::class);
        $this->expectExceptionMessage('Expected the full document, got HTTP 206.');
        try {
            $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'atlas', $this->destination, hash('sha256', 'partial'));
        } finally {
            $this->assertSame(['.', '..'], scandir($this->directory));
        }
    }

    public function test_it_keeps_api_errors_and_cleans_up_the_temporary_file(): void
    {
        $this->http->json(['detail' => 'Original file not found'], status: 404);

        $this->expectException(NotFoundException::class);
        try {
            $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'missing', $this->destination, hash('sha256', 'approved'));
        } finally {
            $this->assertSame(['.', '..'], scandir($this->directory));
        }
    }

    public function test_it_rejects_an_invalid_digest_before_requesting_the_file(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a 64-character hexadecimal SHA-256 digest.');
        try {
            $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'atlas', $this->destination, 'invalid digest');
        } finally {
            $this->assertSame([], $this->http->requests);
            $this->assertSame(['.', '..'], scandir($this->directory));
        }
    }

    public function test_it_cleans_up_when_the_destination_cannot_be_replaced(): void
    {
        mkdir($this->destination);
        $body = Utils::streamFor('approved');
        $this->http->respond(new Response(200, [], $body));

        $this->expectException(DocumentDownloadException::class);
        $this->expectExceptionMessage('Could not replace the destination file.');
        try {
            $this->hindsight->downloadKnowledgeDocumentToFile('manuals', 'atlas', $this->destination, hash('sha256', 'approved'));
        } finally {
            $this->assertDirectoryExists($this->destination);
            $this->assertFalse($body->isReadable());
            $this->assertDirectoryContainsOnlyDestination();
        }
    }

    private function assertDirectoryContainsOnlyDestination(): void
    {
        $this->assertSame(['.', '..', basename($this->destination)], scandir($this->directory));
    }
}
