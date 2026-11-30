<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

/**
 * The verdict of one provider behind an aggregating auditor, such as Snyk behind skills.sh.
 *
 * @psalm-immutable
 */
final class ProviderVerdict
{
    /**
     * @param non-empty-string $provider provider slug, e.g. `snyk`
     * @param string|null $riskLevel the provider's own risk scale, verbatim
     * @param list<string> $categories issue categories the provider names
     * @param string|null $auditedAt when the provider scanned the skill, ISO 8601
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $provider,
        public readonly VerdictStatus $status,
        public readonly ?string $riskLevel = null,
        public readonly ?string $summary = null,
        public readonly array $categories = [],
        public readonly ?string $auditedAt = null,
    ) {}

    /**
     * @throws \InvalidArgumentException when `$data` is not a serialized provider verdict
     *
     * @psalm-pure
     */
    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data)) {
            throw new \InvalidArgumentException('a provider verdict must be an object');
        }
        /** @var mixed $provider */
        $provider = $data['provider'] ?? null;
        /** @var mixed $status */
        $status = $data['status'] ?? null;
        $status = \is_string($status) ? VerdictStatus::tryFrom($status) : null;
        if (!\is_string($provider) || $provider === '' || $status === null) {
            throw new \InvalidArgumentException('a provider verdict needs a provider and a status');
        }
        $categories = self::strings($data['categories'] ?? null);

        return new self(
            $provider,
            $status,
            self::optionalString($data['riskLevel'] ?? null),
            self::optionalString($data['summary'] ?? null),
            $categories,
            self::optionalString($data['auditedAt'] ?? null),
        );
    }

    /**
     * The string items of a JSON list; anything else yields an empty list.
     *
     * @return list<string>
     *
     * @psalm-pure
     */
    public static function strings(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $strings = [];
        /** @var mixed $item */
        foreach ($value as $item) {
            if (\is_string($item)) {
                $strings[] = $item;
            }
        }

        return $strings;
    }

    /**
     * @return array<non-empty-string, mixed>
     *
     * @psalm-mutation-free
     */
    public function toArray(): array
    {
        return \array_filter([
            'provider' => $this->provider,
            'status' => $this->status->value,
            'riskLevel' => $this->riskLevel,
            'summary' => $this->summary,
            'categories' => $this->categories === [] ? null : $this->categories,
            'auditedAt' => $this->auditedAt,
        ], static fn(mixed $value): bool => $value !== null);
    }

    /**
     * @psalm-pure
     */
    private static function optionalString(mixed $value): ?string
    {
        return \is_string($value) && $value !== '' ? $value : null;
    }
}
