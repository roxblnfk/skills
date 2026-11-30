<?php

declare(strict_types=1);

namespace LLM\Skills\Audit;

use Internal\Path;

/**
 * One skill on its way to the target, as the audit pipeline sees it.
 *
 * @psalm-immutable
 */
final class AuditSubject
{
    /**
     * @param non-empty-string $name skill directory name
     * @param non-empty-string $packageName donor the skill comes from
     * @param Path $directory absolute skill directory to audit
     * @param non-empty-string $contentHash {@see ContentHasher} hash of `$directory`
     * @param non-empty-string|null $canonicalName `name` from the `SKILL.md` frontmatter, the
     *        identity registries know the skill by; `null` falls back to `$name`
     * @param non-empty-string|null $repository GitHub `owner/repo` the donor is published from
     * @param bool|null $repositoryPublic whether `$repository` is known to be public: `true`
     *        for a package served by packagist.org, `null` when nobody checked yet
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly string $name,
        public readonly string $packageName,
        public readonly Path $directory,
        public readonly string $contentHash,
        public readonly ?string $canonicalName = null,
        public readonly ?string $repository = null,
        public readonly ?bool $repositoryPublic = null,
    ) {}

    /**
     * `package:skill`, the label output uses.
     *
     * @psalm-mutation-free
     */
    public function label(): string
    {
        return $this->packageName . ':' . $this->name;
    }

    /**
     * @return non-empty-string
     *
     * @psalm-mutation-free
     */
    public function registryName(): string
    {
        return $this->canonicalName ?? $this->name;
    }
}
