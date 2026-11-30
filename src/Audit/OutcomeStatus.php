<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * What the audit pipeline decided for one skill.
 */
enum OutcomeStatus: string
{
    /**
     * Matched an `exclude` rule; installed without an audit.
     */
    case Excluded = 'excluded';

    /**
     * Every verdict is better than `fail-on`, and no required step is missing.
     */
    case Passed = 'passed';

    /**
     * No step gave a verdict and none is required; installed with a warning.
     */
    case Unaudited = 'unaudited';

    /**
     * A verdict reached `fail-on`, or a required step gave none; not installed.
     */
    case Blocked = 'blocked';

    /**
     * @psalm-mutation-free
     */
    public function allowsInstall(): bool
    {
        return $this !== self::Blocked;
    }
}
