<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit;

use LLM\Skills\Audit\AuditFinding;
use LLM\Skills\Validation\Severity;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(AuditFinding::class)]
final class AuditFindingTest
{
    public function roundTripsAFullFinding(): void
    {
        $finding = new AuditFinding(Severity::Warning, 'curl-pipe', 'pipes curl into sh', 'scripts/x.sh', 7);

        $copy = AuditFinding::fromArray($finding->toArray());

        Assert::same($finding->toArray(), [
            'severity' => 'WARN',
            'code' => 'curl-pipe',
            'message' => 'pipes curl into sh',
            'file' => 'scripts/x.sh',
            'line' => 7,
        ]);
        Assert::equals($copy, $finding);
        Assert::same($copy->location(), 'scripts/x.sh:7');
    }

    public function omitsAMissingFileAndLine(): void
    {
        $finding = new AuditFinding(Severity::Error, 'x', 'whole skill');

        Assert::same($finding->toArray(), ['severity' => 'ERROR', 'code' => 'x', 'message' => 'whole skill']);
        Assert::equals(AuditFinding::fromArray($finding->toArray()), $finding);
        Assert::null($finding->location());
    }

    public function locationWithoutALineIsTheFile(): void
    {
        Assert::same((new AuditFinding(Severity::Info, 'x', 'm', 'SKILL.md'))->location(), 'SKILL.md');
    }

    #[DataSet(['nope'], 'not an array')]
    #[DataSet([['code' => 'x', 'message' => 'm']], 'no severity')]
    #[DataSet([['severity' => 'FATAL', 'code' => 'x', 'message' => 'm']], 'unknown severity')]
    #[DataSet([['severity' => 'ERROR', 'code' => '', 'message' => 'm']], 'empty code')]
    #[DataSet([['severity' => 'ERROR', 'code' => 'x']], 'no message')]
    #[DataSet([['severity' => 'ERROR', 'code' => 'x', 'message' => 'm', 'file' => 3]], 'file not a string')]
    #[DataSet([['severity' => 'ERROR', 'code' => 'x', 'message' => 'm', 'line' => 0]], 'line zero')]
    #[DataSet([['severity' => 'ERROR', 'code' => 'x', 'message' => 'm', 'line' => '3']], 'line as string')]
    public function rejectsMalformedInput(mixed $data): never
    {
        Expect::exception(\InvalidArgumentException::class);

        AuditFinding::fromArray($data);
    }
}
