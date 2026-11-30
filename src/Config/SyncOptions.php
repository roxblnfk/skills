<?php

declare(strict_types=1);

namespace LLM\Skills\Config;

/**
 * Runtime options derived from CLI input (positional args + flags).
 *
 * Kept separate from {@see ProjectConfig} because their lifetimes and
 * provenance differ: project config is durable (lives in `composer.json`),
 * sync options are per-invocation (live in `argv`).
 *
 * @psalm-immutable
 */
final class SyncOptions
{
    /**
     * @param list<VendorPattern> $packageFilters positional `<package>` args; empty list means "all donor packages"
     * @param list<VendorPattern> $extraTrusted `--trust=` entries, added on top of project + builtin trust lists
     * @param non-empty-string|null $targetOverride `--target=` override (raw, resolved against `getcwd()` later)
     * @param bool $interactive propagated from {@see \Symfony\Component\Console\Input\InputInterface::isInteractive()}
     * @param bool $dryRun when `true`, the runner prints what would happen but does not write any files
     * @param bool|null $discovery `--discovery/-d` CLI flag: `true` to opt in, `false` to opt out,
     *         `null` (default) to defer to project config (`extra.skills.discovery`)
     * @param list<non-empty-string>|null $aliasOverrides `--alias=` overrides: `null` means "use the project's
     *         configured aliases", a list (including the empty one) means "the CLI list replaces project
     *         config entirely". Symmetric with {@see $targetOverride}: passing `--alias` at all is an
     *         explicit takeover, never a merge.
     * @param bool $autoMigrate when `true` (default), the runner will move a legacy inline
     *         `extra.skills` block into `skills.json` before doing the sync. Set to `false` by
     *         read-mode-adjacent callers (today: the `post-install-cmd` auto-sync hook) that
     *         must not rewrite the user's `composer.json` mid-install.
     * @param non-empty-string|null $fromFilter `--from=<id>` scope. When set,
     *         the runner keeps only donors whose {@see VendorConfig::$provenance} matches
     *         this id. The vocabulary is shared with `skills.json` `dependencies.{id}` and
     *         `sources[].from`.
     * @param bool|null $clean `--clean` / `--no-clean`: `true` deletes installed skills before
     *         copying, `false` replaces only the skills the run writes, `null` (default) defers to
     *         the `skills.json` `clean` key. {@see isScoped()} narrows what a scoped run is
     *         allowed to delete.
     * @param AuditOnly|null $auditOnly set by `skills:audit`: the run stops after auditing the
     *         skills a sync would write, and writes nothing but the audit cache
     *
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly array $packageFilters,
        public readonly array $extraTrusted,
        public readonly ?string $targetOverride,
        public readonly bool $interactive,
        public readonly bool $dryRun = false,
        public readonly ?bool $discovery = null,
        public readonly ?array $aliasOverrides = null,
        public readonly bool $autoMigrate = true,
        public readonly ?string $fromFilter = null,
        public readonly ?bool $clean = null,
        public readonly ?AuditOnly $auditOnly = null,
    ) {}

    /**
     * @psalm-pure
     */
    public static function default(): self
    {
        return new self(
            packageFilters: [],
            extraTrusted: [],
            targetOverride: null,
            interactive: false,
            dryRun: false,
            discovery: null,
            aliasOverrides: null,
        );
    }

    /**
     * `true` when the user specified one or more positional package patterns;
     * `false` when sync should consider every installed donor package.
     *
     * @psalm-mutation-free
     */
    public function hasPackageFilters(): bool
    {
        return $this->packageFilters !== [];
    }

    /**
     * `true` when this run only considers part of the donor set — a positional
     * package pattern or `--from`. Such a run cannot see the donors it filtered
     * out, so {@see \LLM\Skills\Sync\PurgePlanner} restricts `--clean` to skills
     * it is about to write back.
     *
     * @psalm-mutation-free
     */
    public function isScoped(): bool
    {
        return $this->packageFilters !== [] || $this->fromFilter !== null;
    }

    /**
     * These options over the whole donor set: no package or `--from` filter.
     *
     * @psalm-mutation-free
     */
    public function unscoped(): self
    {
        return new self(
            packageFilters: [],
            extraTrusted: $this->extraTrusted,
            targetOverride: $this->targetOverride,
            interactive: $this->interactive,
            dryRun: $this->dryRun,
            discovery: $this->discovery,
            aliasOverrides: $this->aliasOverrides,
            autoMigrate: $this->autoMigrate,
            fromFilter: null,
            clean: $this->clean,
            auditOnly: $this->auditOnly,
        );
    }

    /**
     * @param non-empty-string $packageName
     *
     * @psalm-mutation-free
     */
    public function matchesFilter(string $packageName): bool
    {
        if ($this->packageFilters === []) {
            return true;
        }

        foreach ($this->packageFilters as $pattern) {
            if ($pattern->matches($packageName)) {
                return true;
            }
        }

        return false;
    }
}
