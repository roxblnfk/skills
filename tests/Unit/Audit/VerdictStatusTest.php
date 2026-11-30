<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit;

use LLM\Skills\Audit\VerdictStatus;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(VerdictStatus::class)]
final class VerdictStatusTest
{
    public function ranksFromPassToFail(): void
    {
        $ranks = \array_map(static fn(VerdictStatus $s): int => $s->rank(), [
            VerdictStatus::Pass,
            VerdictStatus::Unknown,
            VerdictStatus::Warn,
            VerdictStatus::Fail,
        ]);

        Assert::same($ranks, [0, 1, 2, 3]);
    }

    /**
     * @param list<VerdictStatus> $statuses
     */
    #[DataSet([[], null], 'empty list')]
    #[DataSet([[VerdictStatus::Pass], VerdictStatus::Pass], 'single')]
    #[DataSet([[VerdictStatus::Warn, VerdictStatus::Pass, VerdictStatus::Unknown], VerdictStatus::Warn], 'warn first')]
    #[DataSet([[VerdictStatus::Pass, VerdictStatus::Fail, VerdictStatus::Warn], VerdictStatus::Fail], 'fail in the middle')]
    #[DataSet([[VerdictStatus::Pass, VerdictStatus::Unknown], VerdictStatus::Unknown], 'unknown beats pass')]
    public function worstPicksTheHighestRank(array $statuses, ?VerdictStatus $expected): void
    {
        Assert::same(VerdictStatus::worst($statuses), $expected);
    }

    #[DataSet([VerdictStatus::Pass, VerdictStatus::Unknown, false], 'pass below unknown')]
    #[DataSet([VerdictStatus::Unknown, VerdictStatus::Unknown, true], 'unknown at unknown')]
    #[DataSet([VerdictStatus::Warn, VerdictStatus::Unknown, true], 'warn above unknown')]
    #[DataSet([VerdictStatus::Warn, VerdictStatus::Fail, false], 'warn below fail')]
    #[DataSet([VerdictStatus::Fail, VerdictStatus::Fail, true], 'fail at fail')]
    #[DataSet([VerdictStatus::Fail, VerdictStatus::Warn, true], 'fail above warn')]
    public function reachesMeansTheThresholdOrWorse(VerdictStatus $status, VerdictStatus $threshold, bool $expected): void
    {
        Assert::same($status->reaches($threshold), $expected);
    }
}
