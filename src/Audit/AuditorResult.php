<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * What an {@see Auditor} concluded about one skill, before the pipeline stamps it into an
 * {@see AuditVerdict}.
 *
 * @psalm-immutable
 */
final class AuditorResult
{
    /**
     * @param list<AuditFinding> $findings
     * @param list<ProviderVerdict> $providers
     * @param string|null $sourceAuditedAt when a remote auditor scanned the skill, ISO 8601;
     *        `null` when the scan ran just now
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly VerdictStatus $status,
        public readonly array $findings = [],
        public readonly array $providers = [],
        public readonly ?string $sourceAuditedAt = null,
    ) {}
}
