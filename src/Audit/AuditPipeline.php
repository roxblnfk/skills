<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use LLM\Skills\Audit\Config\AuditConfig;

/**
 * Runs the configured steps over a skill and decides whether it may be installed.
 *
 * Steps run in order. A cached verdict that is still valid replaces the run. A verdict that
 * reaches `fail-on` blocks the skill and stops the remaining steps, so a cheap local rule
 * spares an expensive LLM call. A step that cannot answer is retried by its policy and then
 * recorded as a failure, which blocks the skill only when the step is required. In CI, steps
 * that need the network or external programs are deferred unless `run-in-ci` is set.
 *
 * @internal
 */
final class AuditPipeline
{
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /**
     * @param list<AuditStep> $steps
     * @param bool $ci whether the run happens in a CI job
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     * @param (\Closure(int): void)|null $sleep waits the given milliseconds between retries
     * @param bool $readCache when `false`, every step runs again; new verdicts still replace
     *        the cached ones
     */
    public function __construct(
        private readonly AuditConfig $config,
        private readonly array $steps,
        private readonly AuditCache $cache,
        private readonly bool $ci = false,
        ?\Closure $clock = null,
        ?\Closure $sleep = null,
        private readonly bool $readCache = true,
    ) {
        $this->clock = $clock ?? static fn(): \DateTimeImmutable => new \DateTimeImmutable();
        $this->sleep = $sleep ?? static function (int $ms): void {
            \usleep($ms * 1000);
        };
    }

    public function audit(AuditSubject $subject): AuditOutcome
    {
        if ($this->config->excludes($subject)) {
            return new AuditOutcome($subject, OutcomeStatus::Excluded);
        }

        $verdicts = [];
        $cached = [];
        $failures = [];
        $deferred = [];
        $reasons = [];
        foreach ($this->steps as $step) {
            $config = $step->config;
            $auditor = $step->auditor;
            $hit = $this->readCache ? $this->cache->find(
                $subject->contentHash,
                $config->id,
                $auditor->fingerprint(),
                $auditor->version(),
                $config->ttl,
                ($this->clock)(),
            ) : null;
            if ($hit !== null) {
                $verdicts[] = $hit;
                $cached[] = $config->id;
            } elseif ($this->ci && !$this->config->runInCi && !$auditor->offline()) {
                $deferred[] = $config->id;
                if ($config->required) {
                    $reasons[] = \sprintf('required step "%s" does not run in CI and has no cached verdict', $config->id);
                }
                continue;
            } else {
                $verdict = $this->run($step, $subject, $failures);
                if ($verdict === null) {
                    continue;
                }
                $this->cache->store($verdict);
                $verdicts[] = $verdict;
            }

            $last = $verdicts[\count($verdicts) - 1];
            if ($last->status->reaches($this->config->failOn)) {
                $reasons[] = \sprintf('step "%s" returned %s', $config->id, $last->status->value);
                break;
            }
        }

        foreach ($failures as $failure) {
            if ($failure->required) {
                $reasons[] = \sprintf('required step "%s" failed: %s', $failure->auditor, $failure->reason);
            }
        }

        $status = match (true) {
            $reasons !== [] => OutcomeStatus::Blocked,
            $verdicts === [] => OutcomeStatus::Unaudited,
            default => OutcomeStatus::Passed,
        };

        return new AuditOutcome($subject, $status, $verdicts, $cached, $failures, $deferred, $reasons);
    }

    /**
     * @param list<AuditFailure> $failures receives the failure when every try failed
     */
    private function run(AuditStep $step, AuditSubject $subject, array &$failures): ?AuditVerdict
    {
        $config = $step->config;
        $attempt = 0;
        while (true) {
            ++$attempt;
            try {
                $result = $step->auditor->audit($subject);
            } catch (AuditException $e) {
                if ($e->retryable && $attempt < $config->retry->attempts) {
                    ($this->sleep)($config->retry->delayAfter($attempt, $e->retryAfter));
                    continue;
                }
                $failures[] = new AuditFailure($config->id, $e->getMessage(), $attempt, $config->required);

                return null;
            }

            return AuditVerdict::of(
                $result,
                $config->id,
                $step->auditor->fingerprint(),
                $step->auditor->version(),
                $subject->contentHash,
                ($this->clock)(),
            );
        }
    }
}
