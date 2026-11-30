<?php

declare(strict_types=1);

namespace LLM\Skills\Audit\Config;

/**
 * How often a step that failed with a retryable error is tried again, and how long to wait.
 *
 * @psalm-immutable
 */
final class RetryPolicy
{
    /**
     * @param positive-int $attempts total tries, the first one included
     * @param int<0, max> $delayMs wait before the second try
     * @param float $backoff multiplier applied to the wait before every further try
     * @param int<0, max> $maxDelayMs upper bound of any single wait, `Retry-After` included
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly int $attempts = 1,
        public readonly int $delayMs = 1000,
        public readonly float $backoff = 2.0,
        public readonly int $maxDelayMs = 30000,
    ) {}

    /**
     * Milliseconds to wait before try number `$attempt + 1`.
     *
     * @param positive-int $attempt the try that just failed
     * @param int|null $retryAfter seconds the remote side asked for
     *
     * @return int<0, max>
     *
     * @psalm-mutation-free
     */
    public function delayAfter(int $attempt, ?int $retryAfter = null): int
    {
        $delay = $retryAfter !== null
            ? $retryAfter * 1000
            : (int) \round((float) $this->delayMs * $this->backoff ** (float) ($attempt - 1));

        return \max(0, \min($delay, $this->maxDelayMs));
    }
}
