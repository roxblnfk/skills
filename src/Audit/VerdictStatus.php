<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * What an auditor concluded about a skill, from best to worst.
 *
 * `unknown` means the auditor answered but has no opinion, as a registry does for a
 * skill it never scanned. A failure to get an answer at all is an {@see AuditFailure},
 * never a status.
 */
enum VerdictStatus: string
{
    case Pass = 'pass';
    case Unknown = 'unknown';
    case Warn = 'warn';
    case Fail = 'fail';

    /**
     * @param list<self> $statuses
     *
     * @psalm-pure
     */
    public static function worst(array $statuses): ?self
    {
        $worst = null;
        foreach ($statuses as $status) {
            if ($worst === null || $status->rank() > $worst->rank()) {
                $worst = $status;
            }
        }

        return $worst;
    }

    /**
     * @psalm-mutation-free
     */
    public function rank(): int
    {
        return match ($this) {
            self::Pass => 0,
            self::Unknown => 1,
            self::Warn => 2,
            self::Fail => 3,
        };
    }

    /**
     * Whether this status is `$threshold` or worse.
     *
     * @psalm-mutation-free
     */
    public function reaches(self $threshold): bool
    {
        return $this->rank() >= $threshold->rank();
    }
}
