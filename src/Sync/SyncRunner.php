<?php

declare(strict_types=1);

namespace LLM\Skills\Sync;

use Composer\IO\IOInterface;
use Internal\Path;
use LLM\Skills\Audit\AuditGate;
use LLM\Skills\Audit\AuditReporter;
use LLM\Skills\Audit\AuditSubject;
use LLM\Skills\Audit\Config\AuditConfig;
use LLM\Skills\Audit\Config\StepConfig;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Composer\CiEnvironment;
use LLM\Skills\Config\AuditOnly;
use LLM\Skills\Config\Exception\MalformedProjectConfig;
use LLM\Skills\Config\LayerChanges;
use LLM\Skills\Config\Mapper\MigrationStatus;
use LLM\Skills\Config\Mapper\ProjectConfigMapper;
use LLM\Skills\Config\Mapper\ProjectConfigMigrator;
use LLM\Skills\Config\ProjectConfig;
use LLM\Skills\Config\SyncOptions;
use LLM\Skills\Config\TrustedVendorRegistry;
use LLM\Skills\Config\TrustedVendors;
use LLM\Skills\Config\VendorConfig;
use LLM\Skills\Discovery\DiscoveryResolver;
use LLM\Skills\Discovery\InstalledSkill;
use LLM\Skills\Discovery\InstalledSkillScanner;
use LLM\Skills\Discovery\MalformedDonor;
use LLM\Skills\Discovery\PackageOrigin;
use LLM\Skills\Discovery\Provider\DonorProvider;
use LLM\Skills\Discovery\Provider\ProviderId;
use LLM\Skills\Discovery\Skill;
use LLM\Skills\Discovery\SkillEnumerator;
use LLM\Skills\Discovery\SourceFailure;
use LLM\Skills\Filesystem\PathContainment;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Shared body of `skills:update` — independent of which entrypoint invoked it.
 *
 * Two entrypoints share this runner:
 *
 * - {@see \LLM\Skills\Composer\Command\Sync} — wired into Composer via the
 *   plugin's {@see \LLM\Skills\Composer\CommandProvider}; the Composer
 *   instance flows into the {@see DonorProvider} (today
 *   {@see \LLM\Skills\Discovery\Provider\ComposerProvider}).
 * - {@see \LLM\Skills\Console\Command\Sync} — the PHAR/binary entrypoint
 *   shipped as `bin/skills`; the Composer instance is bootstrapped
 *   manually via {@see \Composer\Factory::create()}. When that fails
 *   (e.g. no `composer.json` at cwd) the provider becomes inactive
 *   and the runner emits the
 *   `[llm/skills] no donor providers are active — nothing to sync.`
 *   notice and exits 0.
 *
 * Whatever the source, the runner orchestrates the pipeline:
 *
 *   1. Map project config → {@see ProjectConfig}
 *      via `skills.json` (when present) or inline `extra.skills`.
 *   2. {@see DonorProvider::discover()}: enumerate donor packages.
 *   3. {@see DiscoveryResolver}: merge auto-discovered donors that the user
 *      asked for (via `--discovery` or a positional name) into the donor list.
 *   4. {@see SyncPlanner}: trust + filter partitioning → {@see SyncPlan}.
 *   5. {@see SkillEnumerator}: enumerate skill subdirs for approved donors.
 *   6. {@see AuditGate}: when `skills.json` configures an audit, drop the new
 *      and changed skills it blocks; their installed copies stay.
 *   7. {@see PurgePlanner}: under `--clean`, pick the installed skills to
 *      delete first; otherwise the list is empty and only the copied skills are replaced.
 *   8. {@see SyncEngine}: detect conflicts, delete, write files.
 *   9. Format the {@see SyncReport} grouped by package, add a `[failed]` row
 *      for every donor that contributed nothing, and emit the trailing
 *      `[skip]` / `[hint]` diagnostics.
 *
 * Returns {@see Command::SUCCESS} / {@see Command::FAILURE} /
 * {@see Command::INVALID} so both entrypoints can return it as-is.
 */
final class SyncRunner
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly SyncPlanner $planner = new SyncPlanner(),
        private readonly SyncEngine $engine = new SyncEngine(),
        private readonly SkillEnumerator $skillEnumerator = new SkillEnumerator(),
        private readonly ProjectConfigMapper $projectMapper = new ProjectConfigMapper(),
        private readonly DiscoveryResolver $discoveryResolver = new DiscoveryResolver(),
        private readonly SymlinkLinker $symlinkLinker = new SymlinkLinker(),
        private readonly ProjectConfigMigrator $migrator = new ProjectConfigMigrator(),
        private readonly InstalledSkillScanner $installedScanner = new InstalledSkillScanner(),
        private readonly PurgePlanner $purgePlanner = new PurgePlanner(),
        private readonly AuditGate $auditGate = new AuditGate(),
        private readonly AuditReporter $auditReporter = new AuditReporter(),
    ) {}

    /**
     * @param Path $projectRoot consumer project root, typically the entrypoint's cwd
     * @param DonorProvider $provider source of donor packages (Composer today; in future,
     *        also GitHub / npm / skills.sh — see {@see DonorProvider})
     * @param mixed $extra raw `composer.json` `extra` field, or `null` when no
     *        `composer.json` is around (standalone-mode bin run). Drives the legacy
     *        inline `extra.skills` fallback when `skills.json` is absent.
     * @param \Closure():void|null $onConflicts invoked when the run aborts on skill-name conflicts,
     *        which leaves the target untouched
     */
    public function run(
        Path $projectRoot,
        DonorProvider $provider,
        mixed $extra,
        IOInterface $io,
        SyncOptions $options,
        ?\Closure $onConflicts = null,
    ): int {
        // Auto-migration is part of the write-mode contract: any
        // `skills:update` (or `post-update-cmd` auto-sync invocation)
        // moves a legacy inline extra.skills block into the canonical
        // skills.json before doing anything else. Skipped silently
        // when there is no migration to do (skills.json exists, or no
        // inline keys, or no composer.json at all). The
        // `$options->autoMigrate=false` opt-out is used by the
        // `post-install-cmd` hook, which must not rewrite
        // `composer.json` mid-install.
        if ($options->autoMigrate) {
            // Rename a legacy `remote` key to `sources` in an existing
            // skills.json before mapping, so write-mode never maps the
            // deprecated alias. Independent of the extra.skills → skills.json
            // relocation below: the two act on mutually exclusive states
            // (skills.json present vs absent).
            $rename = $this->migrator->renameSourcesKey($projectRoot, $io);
            if ($rename->status === MigrationStatus::Failed) {
                return Command::FAILURE;
            }

            // Fold the legacy trust trio into a `dependencies` block in
            // an existing skills.json, after the sources rename so a
            // fully-legacy file gets both fixes in one write-mode run.
            $restructure = $this->migrator->restructureDependencies($projectRoot, $io);
            if ($restructure->status === MigrationStatus::Failed) {
                return Command::FAILURE;
            }

            $migration = $this->migrator->migrate($projectRoot, $io);
            if ($migration->status === MigrationStatus::Failed) {
                return Command::FAILURE;
            }
            if ($migration->status === MigrationStatus::Migrated) {
                $io->write(\sprintf(
                    '<info>[migrate]</info> moved extra.skills → skills.json (%s)',
                    \implode(', ', $migration->migratedKeys),
                ));
                // The fresh skills.json is now the source of truth;
                // the stale in-memory $extra (still containing the
                // migrated keys) must be discarded so forProject()
                // reads from disk.
                $extra = null;
            }
        }

        try {
            $configResolution = $this->projectMapper->forProject($projectRoot, $extra);
        } catch (MalformedProjectConfig $e) {
            $io->writeError('<error>[llm/skills] ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $project = $configResolution->config;
        $this->emitShadowedKeysWarning($io, $configResolution->ignoredInlineKeys);
        $this->emitDeprecatedSourcesKeyNotice(
            $io,
            $configResolution->usedDeprecatedSourcesKey,
            $configResolution->deprecatedSourcesKeyInline,
        );
        $this->emitDeprecatedDependencyKeysNotice($io, $configResolution->usedDeprecatedDependencyKeys);
        $this->emitLayerChanges($io, $configResolution->layers);

        // No donor provider can contribute. Reasons vary by provider —
        // {@see \LLM\Skills\Discovery\Provider\ComposerProvider} is
        // inactive when no Composer instance was supplied (no composer.json
        // at cwd, or `Factory::create()` threw). The entrypoint emits a
        // `-v` line naming the actual cause; this user-facing notice
        // stays neutral so it stays accurate across all providers
        // (today only Composer, eventually also GitHub / npm / skills.sh).
        if (!$provider->isActive($projectRoot)) {
            $io->write(
                '<comment>[llm/skills] no donor providers are active — nothing to sync. '
                . 'Run with -v for details.</comment>',
            );
            return Command::SUCCESS;
        }

        $builtin = $this->loadBuiltinTrustedVendors();

        // Resolved before discovery: a donor holding the target must not take
        // the copies installed there for its own skills.
        try {
            $target = $this->planner->target($project, $options, $projectRoot);
        } catch (MalformedProjectConfig $e) {
            $io->writeError('<error>[llm/skills] ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $discovery = $provider->discover($projectRoot, $target);
        $this->emitWarnings($io, $discovery->warnings);

        $discoveryActive = $options->discovery ?? $project->discovery;
        $discoveryResolution = $this->discoveryResolver->resolve(
            $discovery->discoverable,
            $discoveryActive,
            $options,
        );
        $donors = [...$discovery->donors, ...$discoveryResolution->included];
        $allDonors = $donors;

        // `--from=<id>` narrows the sync to a single
        // provider's donors. Provenance is tagged at the source
        // (`composer` for ComposerProvider, the entry's `from` for
        // SourceProvider) so a simple equality filter is enough.
        if ($options->fromFilter !== null) {
            $filter = $options->fromFilter;
            $donors = \array_values(\array_filter(
                $donors,
                static fn(VendorConfig $d): bool => $d->provenance === $filter,
            ));
            if ($donors === []) {
                $io->writeError(\sprintf(
                    '<comment>[llm/skills] --from=%s matched no donors</comment>',
                    $filter,
                ));
            }
        }

        $directDeps = $provider->directDependencies($projectRoot);
        try {
            $plan = $this->planner->plan(
                $donors,
                $project,
                $options,
                $builtin,
                $projectRoot,
                $directDeps,
            );
        } catch (MalformedProjectConfig $e) {
            // Containment-check failures (target / alias escapes the
            // project root) surface here. Same UX as inline / skills.json
            // shape errors caught by the mapper above.
            $io->writeError('<error>[llm/skills] ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if ($options->hasPackageFilters() && $plan->approvedDonors === []) {
            $patterns = \implode(
                ', ',
                \array_map(static fn($p): string => $p->raw, $options->packageFilters),
            );
            $io->writeError(\sprintf(
                '<error>[llm/skills] no installed donor package matches: %s</error>',
                $patterns,
            ));
            return Command::INVALID;
        }

        if ($options->dryRun) {
            $io->write('<comment>[dry-run] no files will be written</comment>');
        }

        $enumeration = $this->skillEnumerator->enumerate($plan->approvedDonors, $plan->target);
        $this->emitWarnings($io, $enumeration->warnings);
        foreach ($enumeration->skipped as $notice) {
            $io->writeError('<warning>[skip] ' . $notice->describe() . '</warning>');
        }
        foreach ($enumeration->renamed as $notice) {
            $io->writeError('<warning>[rename] ' . $notice->describe() . '</warning>');
        }

        if ($options->auditOnly !== null) {
            return $this->auditOnly($io, $project, $projectRoot, $plan->target, $enumeration->skills, $discovery->origins, $options->auditOnly);
        }

        // Skills the audit blocks are left out of the copy; their installed copies stay.
        $incoming = $enumeration->skills;
        /** @var array<string, true> $blocked collision keys of the blocked skills */
        $blocked = [];
        if ($project->audit !== null && $project->audit->steps !== []) {
            $gate = $this->auditGate->filter(
                $project->audit,
                $projectRoot,
                $plan->target,
                $incoming,
                $discovery->origins,
                CiEnvironment::detected(),
                persist: !$options->dryRun,
            );
            $this->auditReporter->report($io, $gate);
            $incoming = $gate->allowed;
            foreach ($gate->blocked() as $outcome) {
                $blocked[SkillConflict::collisionKey($outcome->subject->name)] = true;
            }
        }

        // A clean turned on by `skills.json` covers the configured target only;
        // another `--target` directory is one the project never chose to mirror.
        $clean = CleanPolicy::resolve(
            $options->clean,
            $options->clean === null
                && $project->clean
                && $this->isConfiguredTarget($plan->target, $project, $options, $projectRoot),
        );
        $purge = [];
        if ($clean !== null) {
            $narrowed = $options->isScoped();
            // A donor that dropped out contributes no skills, so an unscoped
            // wipe would delete its installed copies with nothing to put back.
            // A donor is lost this way when a `sources[]` entry never resolved or
            // its `extra.skills` block was rejected, and when its skills could
            // not be enumerated (see `droppedDonors`). A vendor package with a
            // rejected block is left out: the user cannot fix it, and it would
            // block every full `--clean`, or keep a clean from `skills.json`
            // narrowed for good, so orphans would never leave the target.
            //
            // Only an unscoped run is at risk. A scoped one deletes a subset of
            // what it is about to write (see {@see PurgePlanner}), so a donor
            // that produced nothing takes nothing with it, and refusing there
            // would let one broken vendor package block the narrow `--clean`
            // that works around it.
            //
            // A donor can fail to resolve and be dropped from enumeration both,
            // so the list is deduplicated before it is named.
            $unrestorable = $narrowed ? [] : \array_values(\array_unique([
                ...\array_map(
                    static fn(SourceFailure $f): string => $f->label,
                    $discovery->failures,
                ),
                ...\array_map(
                    static fn(MalformedDonor $donor): string => $donor->packageName,
                    \array_filter($discovery->malformed, static fn(MalformedDonor $donor): bool => $donor->declared),
                ),
                ...$enumeration->droppedDonors,
            ]));
            if ($unrestorable !== [] && !$clean->refusesPartialRestore()) {
                // Reinstalling only what this run writes is the scoped purge:
                // the skills of a donor that produced nothing stay in place.
                // Its failure rows follow with the copy report.
                $io->writeError(\sprintf(
                    '<warning>[llm/skills] clean narrowed: %s contributed no skills, so only the '
                    . 'skills this run reinstalls are deleted first; the rest are kept.</warning>',
                    \implode(', ', $unrestorable),
                ));
                $narrowed = true;
            } elseif ($unrestorable !== []) {
                // The rows carry each donor's reason, which the refusal alone
                // does not name.
                $this->emitSourceFailures($io, $discovery->failures, $discovery->malformed);
                foreach ($enumeration->dropReasons as $packageName => $reasons) {
                    $io->write('<fg=cyan>' . $packageName . '</>');
                    foreach ($reasons as $reason) {
                        $io->write('  <fg=red;options=bold>[failed]</> ' . $reason);
                    }
                }
                $io->writeError(\sprintf(
                    '<error>[llm/skills] --clean refused: %s contributed no skills, so this run '
                    . 'cannot restore what it would delete. Fix the donor, or narrow the run to '
                    . 'the packages you want reinstalled.</error>',
                    \implode(', ', $unrestorable),
                ));
                return Command::FAILURE;
            }

            $installed = $this->installedScanner->scan($plan->target);
            if ($installed === null && !$clean->refusesUnreadableTarget()) {
                $io->writeError(\sprintf(
                    '<warning>[llm/skills] clean skipped: %s could not be read, so this run '
                    . 'replaces only the skills it writes.</warning>',
                    (string) $plan->target,
                ));
            } elseif ($installed === null) {
                $io->writeError(\sprintf(
                    '<error>[llm/skills] --clean refused: %s could not be read, so this run '
                    . 'cannot tell what is installed there.</error>',
                    (string) $plan->target,
                ));
                return Command::FAILURE;
            } else {
                $purge = $this->planPurge(
                    $io,
                    $plan,
                    \array_values(\array_filter(
                        $installed,
                        static fn(InstalledSkill $s): bool => !isset($blocked[SkillConflict::collisionKey($s->name)]),
                    )),
                    $incoming,
                    $options,
                    $narrowed,
                    confirm: $clean->asksFirst(),
                );
                if ($purge === null) {
                    return Command::SUCCESS;
                }
            }
        }

        $report = $this->engine->sync(
            $incoming,
            $plan->target,
            dryRun: $options->dryRun,
            purge: $purge,
            bystanders: $options->isScoped()
                ? $this->skillEnumerator->enumerate(
                    $this->planner->bystanders($plan, $allDonors, $project, $options, $builtin, $projectRoot, $directDeps),
                    $plan->target,
                )->skills
                : [],
        );

        if ($report->hasConflicts()) {
            foreach ($report->conflicts as $conflict) {
                $io->writeError(\sprintf(
                    '<error>[conflict] skill "%s" declared by: %s</error>',
                    $conflict->name,
                    \implode(', ', $conflict->declarations()),
                ));
            }
            $io->writeError('<error>Sync aborted due to skill-name conflicts; nothing was written.</error>');
            // A failed source is reported even on the abort path: the
            // conflict and the unreachable donor are independent
            // problems, and hiding the second until the first is fixed
            // would cost the user an extra round trip.
            $this->emitSourceFailures($io, $discovery->failures, $discovery->malformed);
            $this->emitTrailingDiagnostics($io, $plan, $discoveryResolution->excluded);
            $onConflicts?->__invoke();
            return Command::FAILURE;
        }

        $this->emitRemoveReport($io, $report->removed, $options->dryRun);
        $this->emitCopyReport($io, $report->copied, $options->dryRun);
        $this->emitSourceFailures($io, $discovery->failures, $discovery->malformed);
        $this->emitSkippedLinkWarnings($io, $report->skippedLinks);
        $this->emitTruncatedDirWarnings($io, $report->truncatedDirs);
        foreach ($report->linkedDestinations as $link) {
            $io->writeError(\sprintf(
                '<warning>[skip] %s: a link inside the target; the sync does not write through it.</warning>',
                $link,
            ));
        }
        $this->emitRemovalFailures($io, $report->removalFailures, $clean?->failsOnRemovalError() === true);
        $this->emitKeptSources($io, $report->keptSources);
        foreach ($report->targetAsSource as $name) {
            $io->writeError(\sprintf(
                '<warning>[skip] %s: its source is the target directory itself, so there is nowhere to copy it.</warning>',
                $name,
            ));
        }

        $verb = $options->dryRun ? 'would sync' : 'synced';
        $io->write(\sprintf(
            '<info>[llm/skills] %s %d skill(s) into %s</info>%s%s',
            $verb,
            \count($report->copied),
            (string) $plan->target,
            $report->removed === []
                ? ''
                : \sprintf(
                    ' <fg=gray>(%s %d)</>',
                    $options->dryRun ? 'would remove' : 'removed',
                    \count($report->removed),
                ),
            $this->formatFailureTally($discovery->failures, $discovery->malformed),
        ));

        $aliasFailed = $this->processAliases($io, $plan, $options->dryRun);

        $this->emitTrailingDiagnostics($io, $plan, $discoveryResolution->excluded);

        // Alias errors fail the run loudly — silent partial success would
        // mask broken `.claude/skills` / `.cursor/skills` aliases on CI.
        // A skill the purge could not delete fails it too, when the policy says
        // so (see {@see CleanPolicy::failsOnRemovalError()}).
        // A skill the audit blocked is a skill the project asked for and did not get.
        return $aliasFailed || $blocked !== [] || ($report->removalFailures !== [] && $clean?->failsOnRemovalError() === true)
            ? Command::FAILURE
            : Command::SUCCESS;
    }

    /**
     * The `skills:audit` run: audit the skills a sync would write, or the ones
     * installed in the target, report every outcome and write nothing but the
     * audit cache. Without an `audit` block the built-in rules run alone.
     *
     * @param list<Skill> $skills what a sync would write
     * @param array<string, PackageOrigin> $origins
     */
    private function auditOnly(
        IOInterface $io,
        ProjectConfig $project,
        Path $projectRoot,
        Path $target,
        array $skills,
        array $origins,
        AuditOnly $mode,
    ): int {
        $config = $project->audit;
        if ($config === null || $config->steps === []) {
            $io->writeError('<comment>[audit] skills.json configures no audit steps; running the built-in rules</comment>');
            $config = new AuditConfig(
                [new StepConfig('rules', 'rules')],
                $config->cache ?? AuditConfig::DEFAULT_CACHE,
                $config->runInCi ?? false,
                $config->exclude ?? [],
                $config->failOn ?? VerdictStatus::Fail,
            );
        }

        if ($mode->installed) {
            $donorSkills = [];
            foreach ($skills as $skill) {
                $donorSkills[SkillConflict::collisionKey($skill->name)] = $skill;
            }
            $skills = [];
            foreach ($this->installedScanner->scan($target) ?? [] as $installed) {
                $donor = $donorSkills[SkillConflict::collisionKey($installed->name)] ?? null;
                $skills[] = new Skill(
                    $installed->name,
                    $donor->canonicalName ?? $installed->name,
                    $installed->dir,
                    $donor->packageName ?? 'installed',
                );
            }
        }

        $gate = $this->auditGate->filter(
            $config,
            $projectRoot,
            $target,
            $skills,
            $origins,
            CiEnvironment::detected(),
            persist: true,
            all: $mode->installed || !$mode->changedOnly,
            readCache: !$mode->noCache,
            onAudit: static function (AuditSubject $subject) use ($io): void {
                $io->writeError('[audit] auditing ' . OutputFormatter::escape($subject->label()), true, IOInterface::VERY_VERBOSE);
            },
        );
        foreach ($gate->warnings as $warning) {
            $io->writeError('<warning>[audit] ' . OutputFormatter::escape($warning) . '</warning>');
        }
        foreach ($gate->outcomes as $outcome) {
            $this->auditReporter->outcome($io, $outcome, listAll: true);
        }

        $blocked = \count($gate->blocked());
        $io->write(\sprintf(
            '%s[audit] %d skill(s) audited, %d blocked%s%s',
            $blocked > 0 ? '<error>' : '<info>',
            \count($gate->outcomes),
            $blocked,
            $gate->unchanged > 0 ? \sprintf(', %d unchanged skipped', $gate->unchanged) : '',
            $blocked > 0 ? '</error>' : '</info>',
        ));

        return $blocked > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Whether this run writes into the target `skills.json` configures: no
     * `--target`, or one that resolves to the same directory.
     */
    private function isConfiguredTarget(
        Path $target,
        ProjectConfig $project,
        SyncOptions $options,
        Path $projectRoot,
    ): bool {
        if ($options->targetOverride === null) {
            return true;
        }

        try {
            $configured = $this->planner->target($project, SyncOptions::default(), $projectRoot);
        } catch (MalformedProjectConfig) {
            return false;
        }

        return PathContainment::isSameLocation($configured, $target);
    }

    /**
     * Resolve `--clean` into the list of installed skills to delete, prompting
     * when the session is interactive.
     *
     * @param list<InstalledSkill> $installed what currently sits in the target
     * @param list<Skill> $incoming skills the approved donors are about to write
     * @param bool $narrowed delete only the installed skills this run writes back
     * @param bool $confirm ask before deleting when the session is interactive
     *
     * @return list<InstalledSkill>|null `null` when the user declined the
     *         prompt and the run must stop without touching the target
     */
    private function planPurge(
        IOInterface $io,
        SyncPlan $plan,
        array $installed,
        array $incoming,
        SyncOptions $options,
        bool $narrowed,
        bool $confirm,
    ): ?array {
        $purge = $this->purgePlanner->plan($installed, $incoming, $narrowed);

        // The prompt lists only what will really be deleted. The full list goes
        // on to the engine, which keeps the source holders again and reports
        // them once the sync has actually run.
        [$deletable] = $this->purgePlanner->partitionSourceHolders($purge, $incoming, $plan->target);

        if ($deletable === [] || $options->dryRun || !$options->interactive || !$confirm) {
            return $purge;
        }

        $io->write(\sprintf(
            '<comment>[llm/skills] --clean will delete %d installed skill(s) under %s:</comment>',
            \count($deletable),
            (string) $plan->target,
        ));
        foreach ($deletable as $installed) {
            $io->write('  <comment>' . $installed->name . '</comment>');
        }

        if (!$io->askConfirmation('<info>Delete them and reinstall? [y/N]:</info> ', false)) {
            $io->write('<comment>[llm/skills] aborted; nothing was written.</comment>');
            return null;
        }

        return $purge;
    }

    /**
     * Process every alias declared in the plan through {@see SymlinkLinker}.
     * Returns `true` if any alias errored — the caller turns that into a
     * non-zero exit code.
     */
    private function processAliases(IOInterface $io, SyncPlan $plan, bool $dryRun): bool
    {
        if ($plan->aliases === []) {
            return false;
        }

        $anyFailed = false;
        foreach ($plan->aliases as $alias) {
            $result = $this->symlinkLinker->link($alias, $plan->target, $dryRun);
            $this->emitAliasOutcome($io, $result);
            if ($result->isFailure()) {
                $anyFailed = true;
            }
        }

        return $anyFailed;
    }

    private function emitAliasOutcome(IOInterface $io, LinkResult $result): void
    {
        $aliasStr = (string) $result->alias;
        $targetStr = (string) $result->target;

        switch ($result->status) {
            case LinkStatus::Created:
                $io->write(\sprintf('<info>[link]</info> %s → %s', $aliasStr, $targetStr));
                return;
            case LinkStatus::Replaced:
                $io->write(\sprintf(
                    '<info>[link]</info> %s → %s (replaced link to %s)',
                    $aliasStr,
                    $targetStr,
                    OutputFormatter::escape((string) $result->previous),
                ));
                return;
            case LinkStatus::AlreadyCorrect:
                $io->write(\sprintf('<info>[link]</info> %s → %s (already correct)', $aliasStr, $targetStr));
                return;
            case LinkStatus::WouldCreate:
                $io->write(\sprintf('<info>[would link]</info> %s → %s', $aliasStr, $targetStr));
                return;
            case LinkStatus::WouldReplace:
                $io->write(\sprintf(
                    '<info>[would link]</info> %s → %s (would replace link to %s)',
                    $aliasStr,
                    $targetStr,
                    OutputFormatter::escape((string) $result->previous),
                ));
                return;
            case LinkStatus::Failed:
                $io->writeError(\sprintf(
                    '<error>[link-failed] %s → %s: %s</error>',
                    $aliasStr,
                    $targetStr,
                    $result->reason ?? 'unknown error',
                ));
                return;
        }
    }

    /**
     * Group copied skills by donor package so a multi-package sync reads as
     * a list of vendor sections, not a flat stream of `name ← package` rows
     * that the eye has to re-sort.
     *
     * Each row shows the canonical name (from the skill's `SKILL.md`
     * `name:` frontmatter) and — when the directory name differs — the
     * directory name dimmed alongside, so the user can tell at a glance
     * what landed on disk vs. what they'd reference by name.
     *
     * @param list<Skill> $copied
     */
    private function emitCopyReport(IOInterface $io, array $copied, bool $dryRun): void
    {
        if ($copied === []) {
            return;
        }

        $action = $dryRun ? '[would copy]' : '[copy]';
        $byPackage = [];
        foreach ($copied as $skill) {
            $byPackage[$skill->packageName][] = $skill;
        }

        foreach ($byPackage as $package => $skills) {
            $io->write('<fg=cyan>' . $package . '</>');
            foreach ($skills as $skill) {
                $row = '  <info>' . $action . '</info> ' . $skill->canonicalName;
                if ($skill->canonicalName !== $skill->name) {
                    // Render the on-disk directory dimmed alongside the
                    // canonical name. Only print when the two diverge —
                    // duplicating the same string in parens is noise.
                    $row .= ' <fg=gray>' . $skill->name . '/</>';
                }
                $io->write($row);
            }
        }
    }

    /**
     * Render the donors that contributed nothing as rows in the same
     * vendor-grouped shape as the copy report above them — `sources[]`
     * entries that never resolved, plus donors whose `extra.skills`
     * block was rejected.
     *
     * These sit inside the listing, not in the `-v` stream, because a
     * donor going missing is exactly what the reader cannot infer from
     * the output: a shorter list of packages looks the same as a
     * correct one. The label takes the place of a package header and the
     * reason the place of the skill rows, so a broken donor occupies the
     * same visual slot as a working one:
     *
     *     acme/skills
     *       [copy] hello
     *     github:acme/other
     *       [failed] no tag matches ^9.0
     *
     * The underlying transport / parser text stays behind `-v` — the
     * summary row names the cause, the detail line explains it.
     *
     * @param list<SourceFailure> $failures
     * @param list<MalformedDonor> $malformed
     */
    private function emitSourceFailures(IOInterface $io, array $failures, array $malformed): void
    {
        foreach ($failures as $failure) {
            $this->emitFailureRow($io, $failure->label, $failure->summary, $failure->detail);
        }
        foreach ($malformed as $donor) {
            $this->emitFailureRow($io, $donor->packageName, $donor->reason, null);
        }
    }

    private function emitFailureRow(
        IOInterface $io,
        string $label,
        string $summary,
        ?string $detail,
    ): void {
        $io->write('<fg=cyan>' . $label . '</>');
        $io->write('  <fg=red;options=bold>[failed]</> ' . $summary);
        if ($detail !== null && $detail !== '') {
            $io->write('    <fg=gray>' . $detail . '</>', verbosity: IOInterface::VERBOSE);
        }
    }

    /**
     * Suffix for the summary line when donors failed, so the count is
     * visible even to a reader who only ever looks at the last line of
     * the output (CI logs, a `| tail -1`).
     *
     * @param list<SourceFailure> $failures
     * @param list<MalformedDonor> $malformed
     *
     * @psalm-pure
     */
    private function formatFailureTally(array $failures, array $malformed): string
    {
        $count = \count($failures) + \count($malformed);
        if ($count === 0) {
            return '';
        }

        return \sprintf(' <fg=red>(%d donor(s) failed)</>', $count);
    }

    /**
     * Emit the "what didn't make it" footer: untrusted donors that were
     * silently dropped, plus the `--discovery` hint when relevant. Lives
     * at the bottom of the output (after the per-package copy report and
     * the summary line) so the reader sees results first and side
     * notices after.
     */
    /**
     * @param list<VendorConfig> $undeclaredCandidates packages still left out of this run (i.e.
     *         {@see DiscoveryResolution::$excluded}); drives the discovery hint
     */
    private function emitTrailingDiagnostics(
        IOInterface $io,
        SyncPlan $plan,
        array $undeclaredCandidates,
    ): void {
        if ($plan->skippedUntrustedNames !== []) {
            $io->writeError(\sprintf(
                '<comment>[skip] %d untrusted package(s) were not synced:</comment>',
                \count($plan->skippedUntrustedNames),
            ));
            foreach ($plan->skippedUntrustedNames as $name) {
                $io->writeError('<comment>  - ' . $name . '</comment>');
            }
            $io->writeError(
                '<comment>       Add them to extra.skills.trusted or rerun with '
                . '--trust=<pattern> (e.g. --trust=acme/skills-pro, --trust=acme/*, --trust=*; '
                . 'repeatable).</comment>',
            );
        }

        if ($undeclaredCandidates !== []) {
            $io->write(\sprintf(
                '<comment>[hint] %d package(s) ship undeclared skills but discovery is off. '
                . 'Rerun with --discovery (-d) to include them, or set discovery: true.</comment>',
                \count($undeclaredCandidates),
            ));
        }
    }

    /**
     * @param list<string> $warnings
     */
    private function emitWarnings(IOInterface $io, array $warnings): void
    {
        foreach ($warnings as $warning) {
            $io->writeError('<comment>[warn] ' . $warning . '</comment>', verbosity: IOInterface::VERBOSE);
        }
    }

    /**
     * Surface the symlinks and junctions the copy step refused to follow.
     * They are skipped for security — a link inside a donor could drag in a
     * tree beyond the skill — but a silent skip is a debugging trap: the user
     * must be able to see why a file did not land. Shown under `-v`, matching
     * the other non-fatal diagnostics.
     *
     * @param list<string> $skippedLinks
     */
    private function emitSkippedLinkWarnings(IOInterface $io, array $skippedLinks): void
    {
        foreach ($skippedLinks as $link) {
            $io->writeError(
                '<comment>[warn] skipped symlink/junction (not followed for security): '
                . $link . '</comment>',
                verbosity: IOInterface::VERBOSE,
            );
        }
    }

    /**
     * Surface the directories where the copy hit its depth backstop and left
     * the nested contents uncopied. Like the skipped links, this is a
     * non-fatal diagnostic shown under `-v`: a silently truncated tree would
     * leave the user unable to see why deeply nested files did not land.
     *
     * @param list<string> $truncatedDirs
     */
    private function emitTruncatedDirWarnings(IOInterface $io, array $truncatedDirs): void
    {
        foreach ($truncatedDirs as $dir) {
            $io->writeError(
                '<comment>[warn] copy depth limit reached; contents below this directory '
                . 'were not copied: ' . $dir . '</comment>',
                verbosity: IOInterface::VERBOSE,
            );
        }
    }

    /**
     * Render the purge phase above the copy listing, in the order the two
     * actually happen, so a skill that is removed and written back reads as
     * one story rather than an unexplained deletion after the fact.
     *
     * @param list<non-empty-string> $removed
     */
    private function emitRemoveReport(IOInterface $io, array $removed, bool $dryRun): void
    {
        if ($removed === []) {
            return;
        }

        $action = $dryRun ? '[would remove]' : '[remove]';
        foreach ($removed as $name) {
            $io->write('  <comment>' . $action . '</comment> ' . $name);
        }
    }

    /**
     * @param list<non-empty-string> $failures
     * @param bool $fatal whether the failures fail the run, which styles them as errors
     *        rather than warnings
     */
    private function emitRemovalFailures(IOInterface $io, array $failures, bool $fatal): void
    {
        $tag = $fatal ? 'error' : 'warning';
        foreach ($failures as $name) {
            $io->writeError(\sprintf(
                '<%s>[remove-failed] %s could not be fully deleted; what remains was merged '
                . 'with the donor copy, not replaced by it.</%s>',
                $tag,
                $name,
                $tag,
            ));
        }
    }

    /**
     * @param list<non-empty-string> $names
     */
    private function emitKeptSources(IOInterface $io, array $names): void
    {
        foreach ($names as $name) {
            $io->writeError(\sprintf(
                '<warning>[kept] %s holds the source of a configured skill, so it was not removed.</warning>',
                $name,
            ));
        }
    }

    /**
     * One line per config layer applied over the shared configuration,
     * naming what it changed, so a personal `skills.local.json` never
     * alters a sync silently.
     *
     * @param list<LayerChanges> $layers
     */
    private function emitLayerChanges(IOInterface $io, array $layers): void
    {
        foreach ($layers as $layer) {
            $io->write('<info>[local]</info> ' . OutputFormatter::escape($layer->describe()));
        }
    }

    /**
     * `skills.json` won the precedence contest but `composer.json` still
     * carries project-level keys under `extra.skills`. Surface their
     * names under `-v` so a confused user can see why their inline
     * `target` (or any other key) had no effect.
     *
     * @param list<non-empty-string> $ignored
     */
    private function emitShadowedKeysWarning(IOInterface $io, array $ignored): void
    {
        if ($ignored === []) {
            return;
        }

        $io->writeError(
            '<comment>[warn] skills.json present; the following extra.skills keys in '
            . 'composer.json are ignored: ' . \implode(', ', $ignored) . '</comment>',
            verbosity: IOInterface::VERBOSE,
        );
    }

    /**
     * The winning config block declared its donor sources under the
     * deprecated `remote` key. Surface a notice at normal verbosity —
     * deprecations should be seen. In write mode the `remote`-to-`sources`
     * in-place rename runs first, so this fires only when migration was
     * suppressed (the `post-install-cmd` auto-sync hook).
     *
     * An inline `remote` is never fetched, and renaming it inline would
     * turn it into the package's donor address book, so that notice
     * points at the migration instead of a rename.
     */
    private function emitDeprecatedSourcesKeyNotice(IOInterface $io, bool $used, bool $inline): void
    {
        if (!$used) {
            return;
        }

        $io->writeError($inline
            ? '<comment>[deprecated] the inline extra.skills.remote list is not fetched; '
                . 'skills:update moves it into "sources" in skills.json</comment>'
            : '<comment>[deprecated] config key "remote" was renamed to "sources"; '
                . 'skills:update migrates the file automatically</comment>');
    }

    /**
     * The winning config block declared trust and donor toggles under
     * the legacy `trusted` / `trusted-replace` / `local` keys instead of
     * the `dependencies` block. Surface a notice at normal verbosity;
     * write mode restructures the file first, so this fires only when
     * migration was suppressed (the `post-install-cmd` auto-sync hook).
     *
     * @param list<non-empty-string> $used legacy keys the block relied on
     */
    private function emitDeprecatedDependencyKeysNotice(IOInterface $io, array $used): void
    {
        if ($used === []) {
            return;
        }

        $io->writeError(\sprintf(
            '<comment>[deprecated] config keys %s were replaced by "dependencies"; '
            . 'skills:update migrates the file automatically</comment>',
            \implode(', ', \array_map(static fn(string $k): string => '"' . $k . '"', $used)),
        ));
    }

    /**
     * @psalm-suppress MissingPureAnnotation,ImpureFunctionCall,ImpureMethodCall reading a file
     *         shipped with the package is conceptually pure but psalm cannot prove it.
     *
     * @psalm-pure
     */
    private function loadBuiltinTrustedVendors(): TrustedVendors
    {
        return (new TrustedVendorRegistry())->loadForProvider(ProviderId::COMPOSER);
    }
}
