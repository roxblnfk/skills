<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\SkillsSh;

use Internal\Path;
use LLM\Skills\Audit\AuditException;
use LLM\Skills\Audit\AuditFinding;
use LLM\Skills\Audit\AuditorResult;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\ProviderVerdict;
use LLM\Skills\Audit\SkillsSh\GithubVisibility;
use LLM\Skills\Audit\SkillsSh\SkillsShAuditor;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Discovery\Provider\Source\Http\HttpException;
use LLM\Skills\Discovery\Provider\Source\Http\HttpResponse;
use LLM\Skills\Validation\Severity;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(SkillsShAuditor::class)]
final class SkillsShAuditorTest
{
    private const GITHUB = 'https://api.github.com/repos/owner/repo';
    private const V1 = 'https://skills.sh/api/v1/skills/audit/owner/repo/my-skill';
    private const LEGACY = 'https://www.skills.sh/tele/audit?source=owner%2Frepo&skills=my-skill';

    public function withoutRepositoryNothingIsAsked(): void
    {
        $http = new RecordingHttpClient([]);

        $result = self::auditor($http)->audit(self::subject(null));

        self::assertUnknown($result, 'not published from a GitHub repository');
        Assert::same($http->requested, []);
    }

    public function aRepositoryKnownToBePublicSkipsGithub(): void
    {
        $http = new RecordingHttpClient([self::V1 => self::json(['audits' => []])]);

        self::auditor($http)->audit(self::subject(public: true));

        Assert::same($http->requested, [self::V1]);
    }

    public function aPrivateRepositoryIsNeverNamedToSkillsSh(): void
    {
        $http = new RecordingHttpClient([self::GITHUB => new HttpResponse(404, '{"message":"Not Found"}')]);

        $result = self::auditor($http)->audit(self::subject());

        self::assertUnknown($result, 'owner/repo is not a public GitHub repository');
        Assert::same($http->requested, [self::GITHUB]);
    }

    public function aRepositoryGithubReportsPrivateIsNotLookedUp(): void
    {
        $http = new RecordingHttpClient([self::GITHUB => new HttpResponse(200, '{"private":true}')]);

        $result = self::auditor($http)->audit(self::subject(public: false));

        Assert::same($result->status, VerdictStatus::Unknown);
        Assert::same($http->requested, [self::GITHUB]);
    }

    public function publishedAuditsGiveTheWorstStatus(): void
    {
        $http = new RecordingHttpClient([self::GITHUB => self::publicRepo(), self::V1 => self::v1Audits()]);

        $result = self::auditor($http)->audit(self::subject());

        Assert::same($http->requested, [self::GITHUB, self::V1]);
        Assert::same($result->status, VerdictStatus::Fail);
        Assert::same($result->sourceAuditedAt, '2026-11-02T08:30:00Z');
        Assert::same(\array_map(static fn(ProviderVerdict $v): array => $v->toArray(), $result->providers), [
            ['provider' => 'agent-trust-hub', 'status' => 'pass', 'riskLevel' => 'LOW', 'auditedAt' => '2026-10-01T10:00:00Z'],
            ['provider' => 'socket', 'status' => 'warn', 'riskLevel' => 'MEDIUM', 'summary' => '1 alert', 'categories' => ['network', 'shell'], 'auditedAt' => '2026-11-02T08:30:00Z'],
            ['provider' => 'snyk', 'status' => 'fail', 'riskLevel' => 'HIGH', 'summary' => 'remote code', 'auditedAt' => '2026-10-15T00:00:00Z'],
        ]);
        Assert::same(\array_map(static fn(AuditFinding $f): array => $f->toArray(), $result->findings), [
            [
                'severity' => 'WARN',
                'code' => 'skills-sh-socket',
                'message' => 'socket rates the skill warn (1 alert); details: https://skills.sh/owner/repo/my-skill/security/socket',
            ],
            [
                'severity' => 'ERROR',
                'code' => 'skills-sh-snyk',
                'message' => 'snyk rates the skill fail (remote code); details: https://skills.sh/owner/repo/my-skill/security/snyk',
            ],
        ]);
    }

    public function anUnratedProviderGivesAnInfoFinding(): void
    {
        $http = new RecordingHttpClient([self::V1 => self::json(['audits' => [['slug' => 'snyk', 'status' => 'pending']]])]);

        $result = self::auditor($http)->audit(self::subject(public: true));

        Assert::same($result->status, VerdictStatus::Unknown);
        Assert::same($result->providers[0]->status, VerdictStatus::Unknown);
        Assert::count($result->findings, 1);
        Assert::same($result->findings[0]->severity, Severity::Info);
        Assert::same($result->findings[0]->code, 'skills-sh-snyk');
        Assert::null($result->sourceAuditedAt);
    }

    public function theProvidersFilterKeepsOnlySelectedVerdicts(): void
    {
        $http = new RecordingHttpClient([self::V1 => self::v1Audits()]);

        $result = self::auditor($http, ['agent-trust-hub', 'socket'])->audit(self::subject(public: true));

        Assert::same($result->status, VerdictStatus::Warn);
        Assert::same(\array_map(static fn(ProviderVerdict $v): string => $v->provider, $result->providers), ['agent-trust-hub', 'socket']);
        Assert::count($result->findings, 1);
        Assert::same($result->findings[0]->code, 'skills-sh-socket');
    }

    public function aFilterLeavingNothingIsUnknown(): void
    {
        $http = new RecordingHttpClient([self::V1 => self::v1Audits()]);

        $result = self::auditor($http, ['zenity'])->audit(self::subject(public: true));

        self::assertUnknown($result, 'no audit of owner/repo/my-skill by the selected providers');
    }

    public function aSkillWithoutPublishedAuditIsUnknown(): void
    {
        $http = new RecordingHttpClient([self::V1 => new HttpResponse(404, '')]);

        $result = self::auditor($http)->audit(self::subject(public: true));

        self::assertUnknown($result, 'skills.sh has no audit of owner/repo/my-skill');
    }

    public function theSkillIsLookedUpByItsCanonicalName(): void
    {
        $subject = new AuditSubject('dir-name', 'acme/skills', Path::create(\sys_get_temp_dir()), 'sha256:test', null, 'owner/repo', true);
        $http = new RecordingHttpClient(['https://skills.sh/api/v1/skills/audit/owner/repo/dir-name' => new HttpResponse(404, '')]);

        self::auditor($http)->audit($subject);

        Assert::same($http->requested, ['https://skills.sh/api/v1/skills/audit/owner/repo/dir-name']);
    }

    public function aRefusedRequestFallsBackToTheLegacyEndpoint(): void
    {
        $http = new RecordingHttpClient([
            self::V1 => new HttpResponse(401, '{"error":"unauthorized"}'),
            self::LEGACY => self::json(['my-skill' => [
                'ath' => ['risk' => 'safe', 'alerts' => 0, 'analyzedAt' => '2026-09-01T00:00:00Z'],
                'socket' => ['risk' => 'Low'],
                'snyk' => ['risk' => 'medium', 'alerts' => 2, 'analyzedAt' => '2026-09-05T00:00:00Z'],
                'zeropath' => ['risk' => 'high'],
                'other' => ['risk' => 'critical'],
                'mystery' => ['risk' => 'weird'],
                'nothing' => [],
                'broken' => 'x',
            ]]),
        ]);

        $result = self::auditor($http)->audit(self::subject(public: true));

        Assert::same($http->requested, [self::V1, self::LEGACY]);
        Assert::same($result->status, VerdictStatus::Fail);
        Assert::same($result->sourceAuditedAt, '2026-09-05T00:00:00Z');
        Assert::same(\array_map(static fn(ProviderVerdict $v): array => $v->toArray(), $result->providers), [
            ['provider' => 'agent-trust-hub', 'status' => 'pass', 'riskLevel' => 'SAFE', 'summary' => '0 alert(s)', 'auditedAt' => '2026-09-01T00:00:00Z'],
            ['provider' => 'socket', 'status' => 'pass', 'riskLevel' => 'LOW'],
            ['provider' => 'snyk', 'status' => 'warn', 'riskLevel' => 'MEDIUM', 'summary' => '2 alert(s)', 'auditedAt' => '2026-09-05T00:00:00Z'],
            ['provider' => 'zeropath', 'status' => 'fail', 'riskLevel' => 'HIGH'],
            ['provider' => 'other', 'status' => 'fail', 'riskLevel' => 'CRITICAL'],
            ['provider' => 'mystery', 'status' => 'unknown', 'riskLevel' => 'WEIRD'],
            ['provider' => 'nothing', 'status' => 'unknown', 'riskLevel' => 'UNKNOWN'],
        ]);
    }

    public function aForbiddenRequestAlsoFallsBack(): void
    {
        $http = new RecordingHttpClient([
            self::V1 => new HttpResponse(403, ''),
            self::LEGACY => self::json(['my-skill' => ['ath' => ['risk' => 'low']]]),
        ]);

        $result = self::auditor($http)->audit(self::subject(public: true));

        Assert::same($result->status, VerdictStatus::Pass);
        Assert::same($result->findings, []);
    }

    public function aLegacyAnswerWithoutTheSkillIsUnknown(): void
    {
        $http = new RecordingHttpClient([
            self::V1 => new HttpResponse(401, ''),
            self::LEGACY => self::json(['other-skill' => ['ath' => ['risk' => 'low']]]),
        ]);

        $result = self::auditor($http)->audit(self::subject(public: true));

        self::assertUnknown($result, 'by the selected providers');
    }

    public function aRefusedRequestWithoutFallbackFails(): void
    {
        $http = new RecordingHttpClient([self::V1 => new HttpResponse(401, '')]);

        $e = self::failure(static fn() => self::auditor($http, legacyFallback: false)->audit(self::subject(public: true)));

        Assert::same($e->getMessage(), 'skills.sh answered 401');
        Assert::false($e->retryable);
        Assert::same($http->requested, [self::V1]);
    }

    public function rateLimitIsRetryableAfterTheGivenDelay(): void
    {
        $http = new RecordingHttpClient([self::V1 => new HttpResponse(429, '', ['retry-after' => '30'])]);

        $e = self::failure(static fn() => self::auditor($http)->audit(self::subject(public: true)));

        Assert::same($e->getMessage(), 'skills.sh answered 429');
        Assert::true($e->retryable);
        Assert::same($e->retryAfter, 30);
    }

    public function serverErrorIsRetryable(): void
    {
        $http = new RecordingHttpClient([self::V1 => new HttpResponse(500, '', ['retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT'])]);

        $e = self::failure(static fn() => self::auditor($http)->audit(self::subject(public: true)));

        Assert::true($e->retryable);
        Assert::null($e->retryAfter);
    }

    public function transportFailureIsRetryable(): void
    {
        $http = new RecordingHttpClient([self::V1 => new HttpException(self::V1, 'connection refused')]);

        $e = self::failure(static fn() => self::auditor($http)->audit(self::subject(public: true)));

        Assert::string($e->getMessage())->startsWith('skills.sh could not be reached:')->contains('connection refused');
        Assert::true($e->retryable);
        Assert::instanceOf($e->getPrevious(), HttpException::class);
    }

    public function fingerprintTracksTheProviderSetOnly(): void
    {
        $http = new RecordingHttpClient([]);
        $base = (new SkillsShAuditor(['snyk', 'socket'], true, $http))->fingerprint();

        Assert::string($base)->matchesRegex('/^sha256:[0-9a-f]{64}$/');
        Assert::same((new SkillsShAuditor(['socket', 'snyk'], false, $http))->fingerprint(), $base);
        Assert::notSame((new SkillsShAuditor(['snyk'], true, $http))->fingerprint(), $base);
    }

    public function isOnlineAndUnversioned(): void
    {
        $auditor = new SkillsShAuditor(http: new RecordingHttpClient([]));

        Assert::false($auditor->offline());
        Assert::null($auditor->version());
    }

    private static function subject(?string $repository = 'owner/repo', ?bool $public = null): AuditSubject
    {
        return new AuditSubject(
            'skill-dir',
            'acme/skills',
            Path::create(\sys_get_temp_dir()),
            'sha256:test',
            'my-skill',
            $repository,
            $public,
        );
    }

    private static function publicRepo(): HttpResponse
    {
        return new HttpResponse(200, '{"full_name":"owner/repo","private":false}');
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function json(array $data, int $status = 200): HttpResponse
    {
        return new HttpResponse($status, \json_encode($data, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<non-empty-string> $providers
     */
    private static function auditor(RecordingHttpClient $http, array $providers = [], bool $legacyFallback = true): SkillsShAuditor
    {
        return new SkillsShAuditor($providers, $legacyFallback, $http, new GithubVisibility($http));
    }

    private static function v1Audits(): HttpResponse
    {
        return self::json(['audits' => [
            ['slug' => 'agent-trust-hub', 'status' => 'pass', 'riskLevel' => 'LOW', 'auditedAt' => '2026-10-01T10:00:00Z'],
            ['slug' => 'socket', 'status' => 'WARN', 'riskLevel' => 'MEDIUM', 'summary' => '1 alert', 'categories' => ['network', 7, 'shell'], 'auditedAt' => '2026-11-02T08:30:00Z'],
            ['slug' => 'snyk', 'status' => 'fail', 'riskLevel' => 'HIGH', 'summary' => 'remote code', 'auditedAt' => '2026-10-15T00:00:00Z'],
            ['status' => 'fail'],
            'garbage',
        ]]);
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

    private static function assertUnknown(AuditorResult $result, string $message): void
    {
        Assert::same($result->status, VerdictStatus::Unknown);
        Assert::count($result->findings, 1);
        Assert::same($result->findings[0]->severity, Severity::Info);
        Assert::same($result->findings[0]->code, 'skills-sh-unknown');
        Assert::string($result->findings[0]->message)->contains($message);
        Assert::same($result->providers, []);
    }
}
