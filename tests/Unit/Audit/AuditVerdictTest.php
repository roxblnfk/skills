<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Audit;

use LLM\Skills\Audit\AuditFinding;
use LLM\Skills\Audit\AuditorResult;
use LLM\Skills\Audit\AuditVerdict;
use LLM\Skills\Audit\ProviderVerdict;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Validation\Severity;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(AuditVerdict::class)]
final class AuditVerdictTest
{
    public function roundTripsAFullVerdictThroughJson(): void
    {
        $verdict = new AuditVerdict(
            VerdictStatus::Warn,
            'skills-sh',
            'fp1',
            '1.2.3',
            'sha256:abc',
            new \DateTimeImmutable('2026-03-04T05:06:07+00:00'),
            [new AuditFinding(Severity::Warning, 'x', 'm', 'SKILL.md', 2)],
            [new ProviderVerdict('snyk', VerdictStatus::Warn, 'medium')],
            '2026-03-01T00:00:00+00:00',
        );

        /** @var mixed $decoded */
        $decoded = \json_decode(\json_encode($verdict->toArray(), \JSON_THROW_ON_ERROR), true);
        $copy = AuditVerdict::fromArray($decoded);

        Assert::equals($copy, $verdict);
        Assert::same($copy->auditedAt->format(\DATE_ATOM), '2026-03-04T05:06:07+00:00');
    }

    public function omitsNullAndEmptyFields(): void
    {
        $verdict = new AuditVerdict(
            VerdictStatus::Pass,
            'rules',
            'fp',
            null,
            'h',
            new \DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );

        Assert::same($verdict->toArray(), [
            'status' => 'pass',
            'auditor' => 'rules',
            'fingerprint' => 'fp',
            'contentHash' => 'h',
            'auditedAt' => '2026-01-01T00:00:00+00:00',
        ]);
        Assert::equals(AuditVerdict::fromArray($verdict->toArray()), $verdict);
    }

    public function ofStampsAnAuditorResult(): void
    {
        $finding = new AuditFinding(Severity::Error, 'x', 'm');
        $provider = new ProviderVerdict('snyk', VerdictStatus::Fail);
        $at = new \DateTimeImmutable('2026-01-01T00:00:00+00:00');

        $verdict = AuditVerdict::of(
            new AuditorResult(VerdictStatus::Fail, [$finding], [$provider], '2025-12-31T00:00:00+00:00'),
            'step',
            'fp',
            '9.9.9',
            'hash',
            $at,
        );

        Assert::same($verdict->status, VerdictStatus::Fail);
        Assert::same($verdict->auditor, 'step');
        Assert::same($verdict->fingerprint, 'fp');
        Assert::same($verdict->version, '9.9.9');
        Assert::same($verdict->contentHash, 'hash');
        Assert::same($verdict->auditedAt, $at);
        Assert::same($verdict->findings, [$finding]);
        Assert::same($verdict->providers, [$provider]);
        Assert::same($verdict->sourceAuditedAt, '2025-12-31T00:00:00+00:00');
    }

    public function theValidBaseOfTheMalformedCasesIsAccepted(): void
    {
        Assert::same(AuditVerdict::fromArray(self::valid())->auditor, 'rules');
    }

    #[DataSet([['status' => 'bad']], 'unknown status')]
    #[DataSet([['auditor' => '']], 'empty auditor')]
    #[DataSet([['fingerprint' => '']], 'empty fingerprint')]
    #[DataSet([['fingerprint' => 5]], 'fingerprint not a string')]
    #[DataSet([['version' => '']], 'empty version')]
    #[DataSet([['version' => 1]], 'version not a string')]
    #[DataSet([['contentHash' => '']], 'empty content hash')]
    #[DataSet([['auditedAt' => 0]], 'time not a string')]
    #[DataSet([['auditedAt' => 'yesterday']], 'time not ISO 8601')]
    #[DataSet([['sourceAuditedAt' => 1]], 'source time not a string')]
    #[DataSet([['findings' => 'none']], 'findings not a list')]
    #[DataSet([['providers' => 'none']], 'providers not a list')]
    #[DataSet([['findings' => [['code' => 'x']]]], 'malformed finding')]
    #[DataSet([['providers' => [['provider' => 'snyk']]]], 'malformed provider')]
    public function rejectsMalformedFields(array $override): never
    {
        Expect::exception(\InvalidArgumentException::class);

        AuditVerdict::fromArray([...self::valid(), ...$override]);
    }

    public function rejectsANonArray(): never
    {
        Expect::exception(\InvalidArgumentException::class);

        AuditVerdict::fromArray('x');
    }

    /**
     * @return array<string, mixed>
     */
    private static function valid(): array
    {
        return [
            'status' => 'pass',
            'auditor' => 'rules',
            'fingerprint' => 'fp',
            'contentHash' => 'h',
            'auditedAt' => '2026-01-01T00:00:00+00:00',
        ];
    }
}
