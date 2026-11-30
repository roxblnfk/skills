<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\SkillsSh;

use LLM\Skills\Discovery\Provider\Source\Http\HttpClient;
use LLM\Skills\Discovery\Provider\Source\Http\HttpException;
use LLM\Skills\Discovery\Provider\Source\Http\HttpResponse;
use LLM\Skills\Info;

/**
 * A GET client that sends no stored credentials, for public lookups where a token would
 * change the answer (a private repository looks public to its owner) or leak to a third party.
 *
 * @internal
 */
final class StreamHttpClient implements HttpClient
{
    /**
     * @param positive-int $timeout seconds
     *
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly int $timeout = 10,
    ) {}

    #[\Override]
    public function get(string $url, array $headers = []): HttpResponse
    {
        $headers += ['User-Agent' => Info::PACKAGE_NAME . '/' . Info::version(), 'Accept' => 'application/json'];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $context = \stream_context_create(['http' => [
            'method' => 'GET',
            'header' => \implode("\r\n", $lines),
            'timeout' => (float) $this->timeout,
            'ignore_errors' => true,
            'follow_location' => 1,
            'max_redirects' => 3,
        ]]);

        $http_response_header = [];
        $body = @\file_get_contents($url, false, $context);
        /**
         * @var list<string> $responseHeaders
         * @psalm-suppress DeprecatedSyntax the replacement function exists only from PHP 8.4
         */
        $responseHeaders = \function_exists('http_get_last_response_headers')
            ? (\http_get_last_response_headers() ?? [])
            : $http_response_header;
        if ($body === false || $responseHeaders === []) {
            $error = \error_get_last();
            throw new HttpException($url, $error['message'] ?? 'no response');
        }

        $status = 0;
        $map = [];
        foreach ($responseHeaders as $line) {
            if (\preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
                // A redirect starts a new header block; the last one belongs to the final response.
                $status = (int) $m[1];
                $map = [];
                continue;
            }
            $colon = \strpos($line, ':');
            if ($colon !== false && $colon > 0) {
                /** @var non-empty-string $name */
                $name = \strtolower(\trim(\substr($line, 0, $colon)));
                $map[$name] = \trim(\substr($line, $colon + 1));
            }
        }

        return new HttpResponse($status, $body, $map);
    }
}
