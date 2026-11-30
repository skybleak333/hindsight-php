<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight;

use Closure;
use Fedoseev\Hindsight\Exceptions\DocumentDownloadException;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** @internal */
final class VerifiedDownload
{
    /** @param Closure(): ResponseInterface $download */
    public static function save(string $destination, string $expectedSha256, Closure $download): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/i', $expectedSha256) !== 1) {
            throw new InvalidArgumentException('Expected a 64-character hexadecimal SHA-256 digest.');
        }
        if ($destination === '' || str_contains($destination, "\0")
            || str_ends_with($destination, '/') || str_ends_with($destination, DIRECTORY_SEPARATOR)
            || in_array(basename($destination), ['.', '..'], true)) {
            throw new InvalidArgumentException('The destination must be a local file path.');
        }

        $directory = realpath(dirname($destination));
        if ($directory === false || ! is_dir($directory)) {
            throw new DocumentDownloadException('The destination directory does not exist.');
        }
        $path = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.basename($destination);

        $temporary = @tempnam($directory, '.hindsight-');
        if ($temporary === false) {
            throw new DocumentDownloadException('Could not create a temporary download file.');
        }

        $output = null;
        try {
            // tempnam() can fall back to the system directory. Keep the rename on the same filesystem.
            if (dirname($temporary) !== $directory) {
                throw new DocumentDownloadException('Could not create a temporary file in the destination directory.');
            }
            $output = @fopen($temporary, 'wb');
            if ($output === false) {
                throw new DocumentDownloadException('Could not open the temporary download file.');
            }

            $response = $download();
            $body = $response->getBody();
            $hash = hash_init('sha256');
            try {
                if ($response->getStatusCode() !== 200) {
                    throw new DocumentDownloadException('Expected the full document, got HTTP '.$response->getStatusCode().'.');
                }
                while (! $body->eof()) {
                    try {
                        $chunk = $body->read(8192);
                    } catch (RuntimeException $error) {
                        throw new DocumentDownloadException('Could not read the original document stream.', previous: $error);
                    }
                    if ($chunk === '') {
                        break;
                    }
                    if (@fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new DocumentDownloadException('Could not write the temporary download file.');
                    }
                    hash_update($hash, $chunk);
                }
                if (! $body->eof()) {
                    throw new DocumentDownloadException('The original document stream stopped before EOF.');
                }
            } finally {
                $body->close();
            }

            $actual = hash_final($hash);
            if (! hash_equals(strtolower($expectedSha256), $actual)) {
                throw new DocumentDownloadException("SHA-256 mismatch for the original document. Expected {$expectedSha256}, got {$actual}.");
            }
            if (! @fflush($output) || ! @fclose($output)) {
                throw new DocumentDownloadException('Could not finish writing the temporary download file.');
            }
            $output = null;
            if (! @rename($temporary, $path)) {
                throw new DocumentDownloadException('Could not replace the destination file.');
            }
            $temporary = null;
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
    }
}
