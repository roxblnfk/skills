<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit;

use LLM\Skills\Audit\ProviderVerdict;
use LLM\Skills\Audit\VerdictStatus;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(ProviderVerdict::class)]
final class ProviderVerdictTest
{
    public function roundTripsAFullVerdict(): void
    {
        $verdict = new ProviderVerdict(
            'snyk',
            VerdictStatus::Warn,
            'medium',
            'two issues',
            ['prompt-injection'],
            '2026-01-02T03:04:05+00:00',
        );

        $copy = ProviderVerdict::fromArray($verdict->toArray());

        Assert::equals($copy, $verdict);
    }

    public function omitsEmptyFields(): void
    {
        $verdict = new ProviderVerdict('socket', VerdictStatus::Pass);

        Assert::same($verdict->toArray(), ['provider' => 'socket', 'status' => 'pass']);
        Assert::equals(ProviderVerdict::fromArray($verdict->toArray()), $verdict);
    }

    public function dropsNonStringOptionalFieldsAndCategories(): void
    {
        $verdict = ProviderVerdict::fromArray([
            'provider' => 'snyk',
            'status' => 'fail',
            'riskLevel' => 5,
            'summary' => '',
            'categories' => ['a', 1, 'b'],
            'auditedAt' => null,
        ]);

        Assert::null($verdict->riskLevel);
        Assert::null($verdict->summary);
        Assert::same($verdict->categories, ['a', 'b']);
        Assert::null($verdict->auditedAt);
    }

    public function stringsOfANonListIsEmpty(): void
    {
        Assert::same(ProviderVerdict::strings('x'), []);
    }

    #[DataSet([42], 'not an array')]
    #[DataSet([['status' => 'pass']], 'no provider')]
    #[DataSet([['provider' => '', 'status' => 'pass']], 'empty provider')]
    #[DataSet([['provider' => 'snyk']], 'no status')]
    #[DataSet([['provider' => 'snyk', 'status' => 'great']], 'unknown status')]
    public function rejectsMalformedInput(mixed $data): never
    {
        Expect::exception(\InvalidArgumentException::class);

        ProviderVerdict::fromArray($data);
    }
}
