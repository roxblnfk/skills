<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\SkillsSh;

use LLM\Skills\Discovery\Provider\Source\Http\HttpClient;
use LLM\Skills\Discovery\Provider\Source\Http\HttpException;
use LLM\Skills\Discovery\Provider\Source\Http\HttpResponse;

/**
 * Stub HttpClient backed by a URL → response map that records every requested URL, so a
 * test can assert which endpoints were asked and which were never touched.
 *
 * @internal
 */
final class RecordingHttpClient implements HttpClient
{
    /** @var list<string> */
    public array $requested = [];

    /**
     * @param array<string, HttpResponse|HttpException> $responses
     */
    public function __construct(
        private readonly array $responses,
    ) {}

    #[\Override]
    public function get(string $url, array $headers = []): HttpResponse
    {
        $this->requested[] = $url;
        if (!isset($this->responses[$url])) {
            throw new \LogicException('unstubbed URL in RecordingHttpClient: ' . $url);
        }
        $response = $this->responses[$url];
        if ($response instanceof HttpException) {
            throw $response;
        }

        return $response;
    }
}
