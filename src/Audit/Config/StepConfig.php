<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\Config;

/**
 * One configured step of the audit pipeline.
 *
 * @psalm-immutable
 */
final class StepConfig
{
    /**
     * @param non-empty-string $type auditor kind: `rules`, `command`, `skills-sh`
     * @param non-empty-string $id unique step name used in output and as the cache key
     * @param bool $required when `true`, a step that fails to answer blocks the skill
     * @param int<1, max>|null $ttl seconds a cached verdict stays valid; `null` keeps it
     *        until the skill, the step configuration or the plugin version changes
     * @param array<non-empty-string, mixed> $options the type-specific keys, as configured
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly bool $required = false,
        public readonly ?int $ttl = null,
        public readonly RetryPolicy $retry = new RetryPolicy(),
        public readonly array $options = [],
    ) {}
}
