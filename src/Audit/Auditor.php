<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * One step of the audit pipeline: looks at a skill and gives a verdict.
 *
 * @psalm-suppress MissingInterfaceImmutableAnnotation auditors read files, run commands
 *         and call services
 */
interface Auditor
{
    /**
     * Hash of everything in the step configuration that can change the verdict. A cached
     * verdict with another fingerprint is stale.
     *
     * @return non-empty-string
     */
    public function fingerprint(): string;

    /**
     * llm/skills version the verdict depends on, so a plugin update re-runs the auditor;
     * `null` when the answer comes from outside the plugin.
     *
     * @return non-empty-string|null
     */
    public function version(): ?string;

    /**
     * Whether the auditor works without the network and external programs, which makes it
     * safe to run in CI.
     */
    public function offline(): bool;

    /**
     * @throws AuditException when no verdict could be reached
     *
     * @psalm-impure
     */
    public function audit(AuditSubject $subject): AuditorResult;
}
