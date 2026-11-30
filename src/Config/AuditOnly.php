<?php

declare(strict_types=1);

namespace LLM\Skills\Config;

/**
 * Options of a `skills:audit` run.
 *
 * @psalm-immutable
 */
final class AuditOnly
{
    /**
     * @param bool $changedOnly audit only skills that differ from their installed copy,
     *        as a sync does; by default every skill a sync would write is audited
     * @param bool $installed audit the skills installed in the target instead of the
     *        donors' copies
     * @param bool $noCache run every step again instead of reusing cached verdicts; the fresh
     *        verdicts replace the cached ones
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly bool $changedOnly = false,
        public readonly bool $installed = false,
        public readonly bool $noCache = false,
    ) {}
}
