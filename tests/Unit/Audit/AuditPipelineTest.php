<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit;

use Internal\Path;
use LLM\Skills\Audit\AuditCache;
use LLM\Skills\Audit\AuditException;
use LLM\Skills\Audit\Auditor;
use LLM\Skills\Audit\AuditorResult;
use LLM\Skills\Audit\AuditOutcome;
use LLM\Skills\Audit\AuditPipeline;
use LLM\Skills\Audit\AuditStep;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\AuditVerdict;
use LLM\Skills\Audit\Config\AuditConfig;
use LLM\Skills\Audit\Config\ExcludeRule;
use LLM\Skills\Audit\Config\RetryPolicy;
use LLM\Skills\Audit\Config\StepConfig;
use LLM\Skills\Audit\OutcomeStatus;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Tests\Unit\Stub\ScriptedAuditor;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(AuditPipeline::class)]
final class AuditPipelineTest
{
    private AuditCache $cache;
    private \DateTimeImmutable $now;

    /** @var list<int> */
    private array $sleeps = [];

    #[BeforeTest]
    public function reset(): void
    {
        $this->cache = AuditCache::inMemory();
        $this->now = new \DateTimeImmutable('2026-05-01T12:00:00+00:00');
        $this->sleeps = [];
    }

    public function anExcludedSkillIsNotAudited(): void
    {
        $auditor = ScriptedAuditor::returning(VerdictStatus::Fail);
        $config = new AuditConfig([], exclude: [new ExcludeRule('acme/*', 'demo')]);

        $outcome = $this->pipeline([self::step('rules', $auditor)], $config)->audit(self::subject());

        Assert::same($outcome->status, OutcomeStatus::Excluded);
        Assert::same($outcome->verdicts, []);
        Assert::same($auditor->calls, 0);
    }

    public function everyStepPassingPassesTheSkill(): void
    {
        $first = ScriptedAuditor::returning(VerdictStatus::Pass);
        $second = ScriptedAuditor::returning(VerdictStatus::Warn);

        $outcome = $this->audit([self::step('rules', $first), self::step('command', $second)]);

        Assert::same($outcome->status, OutcomeStatus::Passed);
        Assert::same(self::ids($outcome), ['rules', 'command']);
        Assert::same($outcome->worst(), VerdictStatus::Warn);
        Assert::same($outcome->blockReasons, []);
        Assert::same($outcome->cached, []);
        Assert::same($outcome->verdicts[0]->contentHash, 'hash');
        Assert::same($outcome->verdicts[0]->auditedAt, $this->now);
    }

    public function aVerdictReachingFailOnBlocksAndStopsTheRemainingSteps(): void
    {
        $later = ScriptedAuditor::returning(VerdictStatus::Pass);

        $outcome = $this->audit(
            [self::step('rules', ScriptedAuditor::returning(VerdictStatus::Warn)), self::step('command', $later)],
            new AuditConfig([], failOn: VerdictStatus::Warn),
        );

        Assert::same($outcome->status, OutcomeStatus::Blocked);
        Assert::same($outcome->blockReasons, ['step "rules" returned warn']);
        Assert::same(self::ids($outcome), ['rules']);
        Assert::same($later->calls, 0);
    }

    public function aVerdictBelowFailOnDoesNotBlock(): void
    {
        $outcome = $this->audit([self::step('rules', ScriptedAuditor::returning(VerdictStatus::Unknown))]);

        Assert::same($outcome->status, OutcomeStatus::Passed);
    }

    public function newVerdictsAreStoredInTheCache(): void
    {
        $this->audit([self::step('rules', ScriptedAuditor::returning(VerdictStatus::Warn))]);

        $stored = $this->cache->find('hash', 'rules', 'fp', null, null, $this->now);

        Assert::notNull($stored);
        Assert::same($stored->status, VerdictStatus::Warn);
    }

    public function aValidCachedVerdictReplacesTheRun(): void
    {
        $this->cache->store(self::verdict('rules', VerdictStatus::Warn, $this->now->modify('-1 hour')));
        $auditor = ScriptedAuditor::returning(VerdictStatus::Pass);

        $outcome = $this->audit([self::step('rules', $auditor, ttl: 7200)]);

        Assert::same($auditor->calls, 0);
        Assert::same($outcome->cached, ['rules']);
        Assert::same($outcome->verdicts[0]->status, VerdictStatus::Warn);
        Assert::same($outcome->status, OutcomeStatus::Passed);
    }

    public function withoutReadingTheCacheAValidVerdictIsRerunAndReplaced(): void
    {
        $this->cache->store(self::verdict('rules', VerdictStatus::Fail, $this->now->modify('-1 hour')));
        $auditor = ScriptedAuditor::returning(VerdictStatus::Pass);

        $outcome = $this->pipeline([self::step('rules', $auditor)], new AuditConfig([]), readCache: false)
            ->audit(self::subject());

        Assert::same($auditor->calls, 1);
        Assert::same($outcome->cached, []);
        Assert::same($outcome->status, OutcomeStatus::Passed);
        $stored = $this->cache->find('hash', 'rules', 'fp', null, null, $this->now);
        Assert::notNull($stored);
        Assert::same($stored->status, VerdictStatus::Pass);
        Assert::same($stored->auditedAt, $this->now);
    }

    public function aCachedVerdictReachingFailOnBlocks(): void
    {
        $this->cache->store(self::verdict('rules', VerdictStatus::Fail, $this->now));
        $later = ScriptedAuditor::returning(VerdictStatus::Pass);

        $outcome = $this->audit([self::step('rules', ScriptedAuditor::returning(VerdictStatus::Pass)), self::step('more', $later)]);

        Assert::same($outcome->status, OutcomeStatus::Blocked);
        Assert::same($outcome->cached, ['rules']);
        Assert::same($later->calls, 0);
    }

    public function aCachedVerdictWithAnotherFingerprintIsRerun(): void
    {
        $this->cache->store(self::verdict('rules', VerdictStatus::Fail, $this->now));
        $auditor = new ScriptedAuditor([new AuditorResult(VerdictStatus::Pass)], fingerprint: 'changed');

        $outcome = $this->audit([self::step('rules', $auditor)]);

        Assert::same($auditor->calls, 1);
        Assert::same($outcome->cached, []);
        Assert::same($outcome->status, OutcomeStatus::Passed);
    }

    public function aCachedVerdictOfAnotherVersionIsRerun(): void
    {
        $this->cache->store(self::verdict('rules', VerdictStatus::Fail, $this->now, version: '1.0.0'));
        $auditor = new ScriptedAuditor([new AuditorResult(VerdictStatus::Pass)], version: '1.1.0');

        $outcome = $this->audit([self::step('rules', $auditor)]);

        Assert::same($auditor->calls, 1);
        Assert::same($outcome->status, OutcomeStatus::Passed);
        Assert::same($outcome->verdicts[0]->version, '1.1.0');
    }

    public function anExpiredCachedVerdictIsRerun(): void
    {
        $this->cache->store(self::verdict('rules', VerdictStatus::Fail, $this->now));
        $this->now = $this->now->modify('+61 seconds');
        $auditor = ScriptedAuditor::returning(VerdictStatus::Pass);

        $outcome = $this->audit([self::step('rules', $auditor, ttl: 60)]);

        Assert::same($auditor->calls, 1);
        Assert::same($outcome->cached, []);
        Assert::same($outcome->status, OutcomeStatus::Passed);
        Assert::same($outcome->verdicts[0]->auditedAt, $this->now);
    }

    public function aRetryableFailureIsRetriedWithBackoff(): void
    {
        $auditor = new ScriptedAuditor([
            new AuditException('timeout', retryable: true),
            new AuditException('timeout', retryable: true),
            new AuditorResult(VerdictStatus::Pass),
        ]);
        $retry = new RetryPolicy(attempts: 3, delayMs: 100, backoff: 2.0, maxDelayMs: 1000);

        $outcome = $this->audit([self::step('remote', $auditor, retry: $retry)]);

        Assert::same($auditor->calls, 3);
        Assert::same($this->sleeps, [100, 200]);
        Assert::same($outcome->failures, []);
        Assert::same($outcome->status, OutcomeStatus::Passed);
    }

    public function retryAfterIsHonouredAndCapped(): void
    {
        $auditor = new ScriptedAuditor([
            new AuditException('slow down', retryable: true, retryAfter: 2),
            new AuditException('slow down', retryable: true, retryAfter: 60),
            new AuditorResult(VerdictStatus::Pass),
        ]);
        $retry = new RetryPolicy(attempts: 3, delayMs: 100, maxDelayMs: 5000);

        $this->audit([self::step('remote', $auditor, retry: $retry)]);

        Assert::same($this->sleeps, [2000, 5000]);
    }

    public function retriesStopAtTheAttemptLimit(): void
    {
        $auditor = new ScriptedAuditor([new AuditException('down', retryable: true)]);

        $outcome = $this->audit([self::step('remote', $auditor, retry: new RetryPolicy(attempts: 3))]);

        Assert::same($auditor->calls, 3);
        Assert::count($this->sleeps, 2);
        Assert::count($outcome->failures, 1);
        Assert::same($outcome->failures[0]->attempts, 3);
        Assert::same($outcome->failures[0]->reason, 'down');
    }

    public function aNonRetryableFailureIsNotRetried(): void
    {
        $auditor = new ScriptedAuditor([new AuditException('bad config'), new AuditorResult(VerdictStatus::Pass)]);

        $outcome = $this->audit([self::step('remote', $auditor, retry: new RetryPolicy(attempts: 5))]);

        Assert::same($auditor->calls, 1);
        Assert::same($this->sleeps, []);
        Assert::same($outcome->failures[0]->attempts, 1);
    }

    public function aFailedOptionalStepIsRecordedWithoutBlocking(): void
    {
        $failing = new ScriptedAuditor([new AuditException('unreachable')]);
        $passing = ScriptedAuditor::returning(VerdictStatus::Pass);

        $outcome = $this->audit([self::step('remote', $failing), self::step('rules', $passing)]);

        Assert::same($outcome->status, OutcomeStatus::Passed);
        Assert::count($outcome->failures, 1);
        Assert::same($outcome->failures[0]->auditor, 'remote');
        Assert::false($outcome->failures[0]->required);
        Assert::same(self::ids($outcome), ['rules']);
        Assert::same($passing->calls, 1);
    }

    public function aFailureIsNotCached(): void
    {
        $this->audit([self::step('remote', new ScriptedAuditor([new AuditException('unreachable')]))]);

        Assert::null($this->cache->find('hash', 'remote', 'fp', null, null, $this->now));
    }

    public function noAnswerFromOptionalStepsLeavesTheSkillUnaudited(): void
    {
        $outcome = $this->audit([
            self::step('one', new ScriptedAuditor([new AuditException('x')])),
            self::step('two', new ScriptedAuditor([new AuditException('y')])),
        ]);

        Assert::same($outcome->status, OutcomeStatus::Unaudited);
        Assert::count($outcome->failures, 2);
        Assert::same($outcome->blockReasons, []);
    }

    public function noStepsLeavesTheSkillUnaudited(): void
    {
        Assert::same($this->audit([])->status, OutcomeStatus::Unaudited);
    }

    public function aFailedRequiredStepBlocks(): void
    {
        $outcome = $this->audit([
            self::step('rules', ScriptedAuditor::returning(VerdictStatus::Pass)),
            self::step('remote', new ScriptedAuditor([new AuditException('unreachable')]), required: true),
        ]);

        Assert::same($outcome->status, OutcomeStatus::Blocked);
        Assert::true($outcome->failures[0]->required);
        Assert::same($outcome->blockReasons, ['required step "remote" failed: unreachable']);
    }

    public function inCiAnOnlineStepWithoutCacheIsDeferred(): void
    {
        $online = ScriptedAuditor::returning(VerdictStatus::Pass, offline: false);
        $offline = ScriptedAuditor::returning(VerdictStatus::Pass);

        $outcome = $this->audit([self::step('remote', $online), self::step('rules', $offline)], ci: true);

        Assert::same($online->calls, 0);
        Assert::same($offline->calls, 1);
        Assert::same($outcome->deferred, ['remote']);
        Assert::same(self::ids($outcome), ['rules']);
        Assert::same($outcome->status, OutcomeStatus::Passed);
    }

    public function inCiOnlyDeferredOptionalStepsLeaveTheSkillUnaudited(): void
    {
        $outcome = $this->audit([self::step('remote', ScriptedAuditor::returning(VerdictStatus::Pass, offline: false))], ci: true);

        Assert::same($outcome->status, OutcomeStatus::Unaudited);
        Assert::same($outcome->deferred, ['remote']);
    }

    public function inCiADeferredRequiredStepBlocks(): void
    {
        $outcome = $this->audit(
            [self::step('remote', ScriptedAuditor::returning(VerdictStatus::Pass, offline: false), required: true)],
            ci: true,
        );

        Assert::same($outcome->status, OutcomeStatus::Blocked);
        Assert::same($outcome->deferred, ['remote']);
        Assert::same($outcome->blockReasons, ['required step "remote" does not run in CI and has no cached verdict']);
    }

    public function inCiRunInCiRunsOnlineSteps(): void
    {
        $online = ScriptedAuditor::returning(VerdictStatus::Pass, offline: false);

        $outcome = $this->audit([self::step('remote', $online)], new AuditConfig([], runInCi: true), ci: true);

        Assert::same($online->calls, 1);
        Assert::same($outcome->deferred, []);
        Assert::same($outcome->status, OutcomeStatus::Passed);
    }

    public function inCiACachedVerdictOfAnOnlineStepIsUsed(): void
    {
        $this->cache->store(self::verdict('remote', VerdictStatus::Warn, $this->now));
        $online = ScriptedAuditor::returning(VerdictStatus::Pass, offline: false);

        $outcome = $this->audit([self::step('remote', $online, required: true)], ci: true);

        Assert::same($online->calls, 0);
        Assert::same($outcome->deferred, []);
        Assert::same($outcome->cached, ['remote']);
        Assert::same($outcome->status, OutcomeStatus::Passed);
    }

    public function outsideCiOnlineStepsRun(): void
    {
        $online = ScriptedAuditor::returning(VerdictStatus::Pass, offline: false);

        $outcome = $this->audit([self::step('remote', $online)]);

        Assert::same($online->calls, 1);
        Assert::same($outcome->deferred, []);
    }

    /**
     * @param non-empty-string $id
     * @param int<1, max>|null $ttl
     */
    private static function step(
        string $id,
        Auditor $auditor,
        bool $required = false,
        ?int $ttl = null,
        RetryPolicy $retry = new RetryPolicy(),
    ): AuditStep {
        return new AuditStep(new StepConfig('rules', $id, $required, $ttl, $retry), $auditor);
    }

    /**
     * @param non-empty-string $step
     * @param non-empty-string|null $version
     */
    private static function verdict(
        string $step,
        VerdictStatus $status,
        \DateTimeImmutable $at,
        ?string $version = null,
    ): AuditVerdict {
        return new AuditVerdict($status, $step, 'fp', $version, 'hash', $at);
    }

    private static function subject(): AuditSubject
    {
        return new AuditSubject('demo', 'acme/skills', Path::create(\sys_get_temp_dir()), 'hash');
    }

    /**
     * @return list<string>
     */
    private static function ids(AuditOutcome $outcome): array
    {
        return \array_map(static fn(AuditVerdict $v): string => $v->auditor, $outcome->verdicts);
    }

    /**
     * @param list<AuditStep> $steps
     */
    private function audit(array $steps, ?AuditConfig $config = null, bool $ci = false): AuditOutcome
    {
        return $this->pipeline($steps, $config ?? new AuditConfig([]), $ci)->audit(self::subject());
    }

    /**
     * @param list<AuditStep> $steps
     */
    private function pipeline(array $steps, AuditConfig $config, bool $ci = false, bool $readCache = true): AuditPipeline
    {
        return new AuditPipeline(
            $config,
            $steps,
            $this->cache,
            $ci,
            fn(): \DateTimeImmutable => $this->now,
            function (int $ms): void {
                $this->sleeps[] = $ms;
            },
            $readCache,
        );
    }
}
