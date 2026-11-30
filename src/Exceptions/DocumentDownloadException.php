<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight\Exceptions;

use RuntimeException;

/** The original file could not be verified or saved to its destination. */
final class DocumentDownloadException extends RuntimeException implements HindsightException
{
}
