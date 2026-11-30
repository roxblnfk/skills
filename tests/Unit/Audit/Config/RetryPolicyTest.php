<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit\Config;

use LLM\Skills\Audit\Config\RetryPolicy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(RetryPolicy::class)]
final class RetryPolicyTest
{
    #[DataSet([1, 1000], 'first retry waits the base delay')]
    #[DataSet([2, 2000], 'second retry doubles')]
    #[DataSet([3, 4000], 'third retry doubles again')]
    #[DataSet([6, 30000], 'capped by the maximum')]
    public function backsOffExponentially(int $attempt, int $expected): void
    {
        Assert::same((new RetryPolicy(attempts: 10))->delayAfter($attempt), $expected);
    }

    public function appliesAFractionalBackoff(): void
    {
        $policy = new RetryPolicy(attempts: 3, delayMs: 100, backoff: 1.5, maxDelayMs: 10000);

        Assert::same($policy->delayAfter(3), 225);
    }

    public function honoursRetryAfterInSeconds(): void
    {
        Assert::same((new RetryPolicy())->delayAfter(1, 5), 5000);
    }

    public function capsRetryAfterByTheMaximum(): void
    {
        Assert::same((new RetryPolicy(maxDelayMs: 2000))->delayAfter(1, 60), 2000);
    }

    public function neverWaitsANegativeTime(): void
    {
        Assert::same((new RetryPolicy())->delayAfter(1, -3), 0);
    }

    public function aZeroMaximumDisablesWaiting(): void
    {
        Assert::same((new RetryPolicy(maxDelayMs: 0))->delayAfter(4), 0);
    }
}
