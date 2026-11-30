<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * An auditor that could not answer: a timeout, an unreachable service, a crashed command.
 * A failure carries no opinion on the skill and is never cached.
 *
 * @psalm-immutable
 */
final class AuditFailure
{
    /**
     * @param non-empty-string $auditor id of the step that failed
     * @param positive-int $attempts how many times the step was tried
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $auditor,
        public readonly string $reason,
        public readonly int $attempts,
        public readonly bool $required,
    ) {}
}
