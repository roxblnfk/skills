<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\Config;

use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\VerdictStatus;

/**
 * The `audit` block of the project configuration.
 *
 * @psalm-immutable
 */
final class AuditConfig
{
    public const DEFAULT_CACHE = 'skills-audit.cache.json';

    /**
     * @param list<StepConfig> $steps in the order they run
     * @param non-empty-string $cache verdict cache file, relative to the project root
     * @param bool $runInCi whether steps that need the network or external programs run in CI;
     *        cached verdicts are used either way
     * @param list<ExcludeRule> $exclude skills installed without an audit
     * @param VerdictStatus $failOn the verdict, or a worse one, that blocks a skill
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly array $steps,
        public readonly string $cache = self::DEFAULT_CACHE,
        public readonly bool $runInCi = false,
        public readonly array $exclude = [],
        public readonly VerdictStatus $failOn = VerdictStatus::Fail,
    ) {}

    /**
     * @psalm-mutation-free
     */
    public function excludes(AuditSubject $subject): bool
    {
        foreach ($this->exclude as $rule) {
            if ($rule->matches($subject)) {
                return true;
            }
        }

        return false;
    }
}
