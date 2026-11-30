<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * One auditor's verdict on one version of a skill: the unit the audit cache stores.
 *
 * A verdict stays valid while the skill content (`$contentHash`), the auditor's
 * configuration (`$fingerprint`) and, for auditors whose logic ships with llm/skills,
 * the plugin version (`$version`) are unchanged, and its age is within the step's TTL.
 *
 * @psalm-immutable
 */
final class AuditVerdict
{
    /**
     * @param non-empty-string $auditor id of the step that produced the verdict
     * @param non-empty-string $fingerprint hash of the step configuration
     * @param non-empty-string|null $version llm/skills version the auditor logic came from;
     *        `null` for auditors whose answer does not depend on it
     * @param non-empty-string $contentHash {@see ContentHasher} hash of the audited skill
     * @param list<AuditFinding> $findings
     * @param list<ProviderVerdict> $providers
     * @param string|null $sourceAuditedAt when a remote auditor scanned the skill, ISO 8601
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly VerdictStatus $status,
        public readonly string $auditor,
        public readonly string $fingerprint,
        public readonly ?string $version,
        public readonly string $contentHash,
        public readonly \DateTimeImmutable $auditedAt,
        public readonly array $findings = [],
        public readonly array $providers = [],
        public readonly ?string $sourceAuditedAt = null,
    ) {}

    /**
     * @throws \InvalidArgumentException when `$data` is not a serialized verdict
     */
    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data)) {
            throw new \InvalidArgumentException('a verdict must be an object');
        }
        /** @var mixed $status */
        $status = $data['status'] ?? null;
        $status = \is_string($status) ? VerdictStatus::tryFrom($status) : null;
        /** @var mixed $auditor */
        $auditor = $data['auditor'] ?? null;
        /** @var mixed $fingerprint */
        $fingerprint = $data['fingerprint'] ?? null;
        /** @var mixed $version */
        $version = $data['version'] ?? null;
        /** @var mixed $contentHash */
        $contentHash = $data['contentHash'] ?? null;
        /** @var mixed $auditedAt */
        $auditedAt = $data['auditedAt'] ?? null;
        /** @var mixed $sourceAuditedAt */
        $sourceAuditedAt = $data['sourceAuditedAt'] ?? null;
        if ($status === null
            || !\is_string($auditor) || $auditor === ''
            || !\is_string($fingerprint) || $fingerprint === ''
            || ($version !== null && (!\is_string($version) || $version === ''))
            || !\is_string($contentHash) || $contentHash === ''
            || !\is_string($auditedAt)
            || ($sourceAuditedAt !== null && !\is_string($sourceAuditedAt))
        ) {
            throw new \InvalidArgumentException('a verdict needs a status, an auditor, a fingerprint, a content hash and a time');
        }
        $time = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $auditedAt);
        if ($time === false) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an ISO 8601 time', $auditedAt));
        }
        /** @var mixed $findings */
        $findings = $data['findings'] ?? [];
        /** @var mixed $providers */
        $providers = $data['providers'] ?? [];
        if (!\is_array($findings) || !\is_array($providers)) {
            throw new \InvalidArgumentException('findings and providers must be lists');
        }

        return new self(
            $status,
            $auditor,
            $fingerprint,
            $version,
            $contentHash,
            $time,
            \array_map(
                static fn(mixed $item): AuditFinding => AuditFinding::fromArray($item),
                \array_values($findings),
            ),
            \array_map(
                static fn(mixed $item): ProviderVerdict => ProviderVerdict::fromArray($item),
                \array_values($providers),
            ),
            $sourceAuditedAt,
        );
    }

    /**
     * @param non-empty-string $auditor
     * @param non-empty-string $fingerprint
     * @param non-empty-string|null $version
     * @param non-empty-string $contentHash
     *
     * @psalm-pure
     */
    public static function of(
        AuditorResult $result,
        string $auditor,
        string $fingerprint,
        ?string $version,
        string $contentHash,
        \DateTimeImmutable $auditedAt,
    ): self {
        return new self(
            $result->status,
            $auditor,
            $fingerprint,
            $version,
            $contentHash,
            $auditedAt,
            $result->findings,
            $result->providers,
            $result->sourceAuditedAt,
        );
    }

    /**
     * @return array<non-empty-string, mixed>
     *
     * @psalm-mutation-free
     */
    public function toArray(): array
    {
        return \array_filter([
            'status' => $this->status->value,
            'auditor' => $this->auditor,
            'fingerprint' => $this->fingerprint,
            'version' => $this->version,
            'contentHash' => $this->contentHash,
            'auditedAt' => $this->auditedAt->format(\DateTimeInterface::ATOM),
            'sourceAuditedAt' => $this->sourceAuditedAt,
            'findings' => $this->findings === []
                ? null
                : \array_map(static fn(AuditFinding $f): array => $f->toArray(), $this->findings),
            'providers' => $this->providers === []
                ? null
                : \array_map(static fn(ProviderVerdict $p): array => $p->toArray(), $this->providers),
        ], static fn(mixed $value): bool => $value !== null);
    }
}
