<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use LLM\Skills\Discovery\Skill;

/**
 * The skills an {@see AuditGate} let through and what it found on the way.
 *
 * @psalm-immutable
 */
final class AuditGateResult
{
    /**
     * @param list<Skill> $allowed skills that may be written
     * @param list<AuditOutcome> $outcomes one per audited skill, in input order
     * @param int $unchanged skills passed without an audit because the installed copy matches
     * @param list<string> $warnings problems with the cache file
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly array $allowed,
        public readonly array $outcomes,
        public readonly int $unchanged = 0,
        public readonly array $warnings = [],
    ) {}

    /**
     * @return list<AuditOutcome>
     *
     * @psalm-mutation-free
     */
    public function blocked(): array
    {
        return \array_values(\array_filter(
            $this->outcomes,
            static fn(AuditOutcome $o): bool => !$o->status->allowsInstall(),
        ));
    }
}
