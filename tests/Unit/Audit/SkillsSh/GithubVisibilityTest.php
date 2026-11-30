<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\SkillsSh;

use LLM\Skills\Audit\AuditException;
use LLM\Skills\Audit\SkillsSh\GithubVisibility;
use LLM\Skills\Discovery\Provider\Source\Http\HttpException;
use LLM\Skills\Discovery\Provider\Source\Http\HttpResponse;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(GithubVisibility::class)]
final class GithubVisibilityTest
{
    private const URL = 'https://api.github.com/repos/owner/repo';

    #[DataSet(['{"private":false}', true], name: 'public')]
    #[DataSet(['{"private":true}', false], name: 'private')]
    #[DataSet(['{"name":"repo"}', false], name: 'no private flag')]
    #[DataSet(['not json', false], name: 'unreadable body')]
    public function readsThePrivateFlag(string $body, bool $public): void
    {
        $visibility = new GithubVisibility(new RecordingHttpClient([self::URL => new HttpResponse(200, $body)]));

        Assert::same($visibility->isPublic('owner/repo'), $public);
    }

    public function notFoundMeansNotPublic(): void
    {
        $visibility = new GithubVisibility(new RecordingHttpClient([self::URL => new HttpResponse(404, '')]));

        Assert::false($visibility->isPublic('owner/repo'));
    }

    public function answersAreRememberedPerRepository(): void
    {
        $http = new RecordingHttpClient([
            self::URL => new HttpResponse(200, '{"private":false}'),
            'https://api.github.com/repos/owner/secret' => new HttpResponse(404, ''),
        ]);
        $visibility = new GithubVisibility($http);

        Assert::true($visibility->isPublic('owner/repo'));
        Assert::true($visibility->isPublic('owner/repo'));
        Assert::false($visibility->isPublic('owner/secret'));
        Assert::false($visibility->isPublic('owner/secret'));
        Assert::same($http->requested, [self::URL, 'https://api.github.com/repos/owner/secret']);
    }

    public function aCustomApiUrlIsUsed(): void
    {
        $http = new RecordingHttpClient(['https://ghe.example/api/v3/repos/owner/repo' => new HttpResponse(200, '{"private":false}')]);

        Assert::true((new GithubVisibility($http, 'https://ghe.example/api/v3/'))->isPublic('owner/repo'));
    }

    #[DataSet([403], name: 'forbidden')]
    #[DataSet([429], name: 'rate limited')]
    #[DataSet([500], name: 'server error')]
    #[DataSet([503], name: 'unavailable')]
    public function unclearAnswersAreRetryable(int $status): void
    {
        $visibility = new GithubVisibility(new RecordingHttpClient([self::URL => new HttpResponse($status, '', ['retry-after' => '60'])]));

        $e = self::failure(static fn() => $visibility->isPublic('owner/repo'));

        Assert::same($e->getMessage(), \sprintf('GitHub answered %d for owner/repo', $status));
        Assert::true($e->retryable);
        Assert::same($e->retryAfter, 60);
    }

    public function otherErrorsAreNotRetryable(): void
    {
        $visibility = new GithubVisibility(new RecordingHttpClient([self::URL => new HttpResponse(401, '')]));

        $e = self::failure(static fn() => $visibility->isPublic('owner/repo'));

        Assert::false($e->retryable);
        Assert::null($e->retryAfter);
    }

    public function transportFailureIsRetryable(): void
    {
        $visibility = new GithubVisibility(new RecordingHttpClient([self::URL => new HttpException(self::URL, 'timeout')]));

        $e = self::failure(static fn() => $visibility->isPublic('owner/repo'));

        Assert::string($e->getMessage())->startsWith('GitHub could not be reached:');
        Assert::true($e->retryable);
    }

    private static function failure(callable $action): AuditException
    {
        try {
            $action();
        } catch (AuditException $e) {
            return $e;
        }
        Assert::fail('an AuditException was expected');
    }
}
