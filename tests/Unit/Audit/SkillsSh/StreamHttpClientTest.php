<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\SkillsSh;

use LLM\Skills\Audit\SkillsSh\StreamHttpClient;
use LLM\Skills\Discovery\Provider\Source\Http\HttpException;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(StreamHttpClient::class)]
final class StreamHttpClientTest
{
    public function anUnreachableHostIsAnHttpException(): never
    {
        Expect::exception(HttpException::class)
            ->withMessageContaining('HTTP request to http://127.0.0.1:1/ failed');

        (new StreamHttpClient(timeout: 2))->get('http://127.0.0.1:1/');
    }
}
