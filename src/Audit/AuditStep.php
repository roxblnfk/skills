<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use LLM\Skills\Audit\Config\StepConfig;

/**
 * A configured step and the auditor that runs it.
 *
 * @psalm-immutable
 */
final class AuditStep
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly StepConfig $config,
        public readonly Auditor $auditor,
    ) {}
}
