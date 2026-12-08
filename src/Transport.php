<?php

declare(strict_types=1);

namespace Fedoseev\Hindsight;

use BackedEnum;
use Composer\InstalledVersions;
use DateTimeInterface;
use InvalidArgumentException;
use Fedoseev\Hindsight\Exceptions\ApiException;
use Fedoseev\Hindsight\Exceptions\ConnectionException;
use Fedoseev\Hindsight\Exceptions\UnexpectedResponseException;
use Fedoseev\Hindsight\Responses\Fields;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Psr7\MultipartStream;
use GuzzleHttp\RequestOptions;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/**
 * Builds API requests, checks responses and decodes JSON payloads.
 *
 * @internal
 */
final class Transport
{
    private readonly string $baseUrl;

    private readonly string $userAgent;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $baseUrl,
        private readonly ?string $apiKey,
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        private readonly array $headers = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->userAgent = 'hindsight-php/'.self::installedVersion();
    }

    /**
     * @param  array<array-key, mixed>|object|null  $body
     * @param  array<string, mixed>  $query  Null values are skipped; list values repeat the key, as FastAPI expects.
     */
    public function send(string $method, string $path, #[SensitiveParameter] array|object|null $body = null, array $query = []): mixed
    {
        $response = $this->sendRequest($method, $path, $body, $query);

        try {
            return self::decode($response);
        } catch (RuntimeException $exception) {
            throw new ConnectionException("Could not read the Hindsight response from {$this->baseUrl}: {$exception->getMessage()}", 0, $exception);
        }
    }

    public function getStream(string $path): ResponseInterface
    {
        return $this->sendRequest('GET', $path, stream: true);
    }

    /**
     * @param  array<array-key, mixed>|object|null  $body
     * @param  array<string, mixed>  $query
     */
    private function sendRequest(string $method, string $path, #[SensitiveParameter] array|object|null $body = null, array $query = [], bool $stream = false): ResponseInterface
    {
        $queryString = self::queryString($query);

        $request = $this->requests
            ->createRequest($method, $this->baseUrl.$path.($queryString === '' ? '' : '?'.$queryString))
            ->withHeader('Accept', $stream ? '*/*' : 'application/json')
            ->withHeader('User-Agent', $this->userAgent);

        if ($this->apiKey !== null && $this->apiKey !== '') {
            $request = $request->withHeader('Authorization', 'Bearer '.$this->apiKey);
        }

        foreach ($this->headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body instanceof MultipartStream) {
            $request = $request
                ->withHeader('Content-Type', 'multipart/form-data; boundary='.$body->getBoundary())
                ->withBody($body);
        } elseif ($body !== null) {
            // Invalid UTF-8, e.g. a truncated multibyte character in user input, becomes U+FFFD instead of failing the call.
            $json = json_encode(
                $body === [] ? new stdClass : $body,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE,
            );

            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream($json));
        }

        try {
            $response = $stream && $this->http instanceof GuzzleClientInterface
                ? $this->http->send($request, [
                    RequestOptions::STREAM => true,
                    RequestOptions::HTTP_ERRORS => false,
                    RequestOptions::ALLOW_REDIRECTS => false,
                ])
                : $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw ConnectionException::from($this->baseUrl, $exception);
        }

        $this->reportIgnoredParameters($method, $path, $response->getHeaderLine('X-Ignored-Params'));

        if ($response->getStatusCode() >= 400) {
            try {
                $payload = self::decode($response);
            } catch (RuntimeException) {
                // The known HTTP status still decides whether an error can be retried.
                $payload = null;
            }

            throw ApiException::fromResponse($response->getStatusCode(), $payload, $response->getReasonPhrase());
        }

        return $response;
    }

    private static function decode(ResponseInterface $response): mixed
    {
        $contents = (string) $response->getBody();
        $decoded = $contents === '' ? null : json_decode($contents, true);

        return $contents !== '' && json_last_error() !== JSON_ERROR_NONE ? $contents : $decoded;
    }

    /**
     * Send a request to an endpoint that answers with a JSON object.
     *
     * @param  array<array-key, mixed>|object|null  $body
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function json(string $method, string $path, #[SensitiveParameter] array|object|null $body = null, array $query = []): array
    {
        $payload = $this->send($method, $path, $body, $query);

        if (! is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            throw new UnexpectedResponseException($method, $path, $payload);
        }

        return Fields::map(['payload' => $payload], 'payload') ?? [];
    }

    private static function installedVersion(): string
    {
        $package = 'fedoseev/hindsight-php';

        if (! class_exists(InstalledVersions::class) || ! InstalledVersions::isInstalled($package)) {
            return 'dev';
        }

        $version = InstalledVersions::getPrettyVersion($package);

        if ($version === null || str_ends_with($version, '-dev')) {
            return 'dev';
        }

        if (preg_match('/^v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?)$/D', $version, $matches) !== 1) {
            return 'dev';
        }

        return $matches[1];
    }

    /**
     * Hindsight accepts unknown query parameters and body fields, ignores them, and names them in this header.
     * A misspelled option would otherwise change the result without any sign, so say so loudly.
     */
    private function reportIgnoredParameters(string $method, string $path, string $header): void
    {
        if ($this->logger === null || trim($header) === '') {
            return;
        }

        $parameters = array_values(array_filter(array_map(trim(...), explode(',', $header)), static fn (string $name): bool => $name !== ''));

        $this->logger->warning(
            'Hindsight ignored unknown parameters: '.implode(', ', $parameters)." ({$method} {$path})",
            ['parameters' => $parameters, 'method' => $method, 'path' => $path],
        );
    }

    /**
     * Encode a path template such as "/v1/default/banks/%s/memories" with each value URL-encoded.
     */
    public static function path(string $template, string ...$values): string
    {
        return sprintf($template, ...array_map(rawurlencode(...), $values));
    }

    public static function value(mixed $value): mixed
    {
        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            default => $value,
        };
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private static function queryString(array $query): string
    {
        $pairs = [];

        foreach ($query as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                if ($item === null) {
                    continue;
                }

                $item = self::value($item);
                $text = match (true) {
                    is_bool($item) => $item ? 'true' : 'false',
                    is_scalar($item) => (string) $item,
                    default => throw new InvalidArgumentException("Query parameter '{$name}' must be a scalar, an enum or a date."),
                };

                $pairs[] = rawurlencode((string) $name).'='.rawurlencode($text);
            }
        }

        return implode('&', $pairs);
    }
}
