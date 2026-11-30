<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * Everything the audit pipeline learned about one skill and what it decided.
 *
 * @psalm-immutable
 */
final class AuditOutcome
{
    /**
     * @param list<AuditVerdict> $verdicts one per step that answered, in step order
     * @param list<non-empty-string> $cached ids of the steps whose verdict came from the cache
     * @param list<AuditFailure> $failures steps that could not answer
     * @param list<non-empty-string> $deferred ids of the steps not run because they need the
     *        network or external programs in CI, and had no cached verdict
     * @param list<string> $blockReasons why a {@see OutcomeStatus::Blocked} skill was blocked
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly AuditSubject $subject,
        public readonly OutcomeStatus $status,
        public readonly array $verdicts = [],
        public readonly array $cached = [],
        public readonly array $failures = [],
        public readonly array $deferred = [],
        public readonly array $blockReasons = [],
    ) {}

    /**
     * The worst verdict over all steps, `null` when no step answered.
     *
     * @psalm-mutation-free
     */
    public function worst(): ?VerdictStatus
    {
        return VerdictStatus::worst(\array_map(static fn(AuditVerdict $v): VerdictStatus => $v->status, $this->verdicts));
    }
}
