<?php

declare(strict_types=1);

namespace LLM\Skills\Discovery\Provider\Source;

use Internal\Path;
use LLM\Skills\Config\Exception\MalformedVendorConfig;
use LLM\Skills\Config\Mapper\VendorConfigMapper;
use LLM\Skills\Config\VendorConfig;
use LLM\Skills\Discovery\DonorDiscoveryResult;
use LLM\Skills\Discovery\MalformedDonor;
use LLM\Skills\Discovery\PackageOrigin;
use LLM\Skills\Discovery\Provider\DonorProvider;
use LLM\Skills\Discovery\SourceFailure;

/**
 * {@see DonorProvider} for donors fetched from arbitrary repository
 * URLs — anything Composer's VCS layer can resolve
 * (GitHub/GitLab/Bitbucket HTTPS or SSH, plain `git://`, Mercurial,
 * etc.).
 *
 * Pipeline: the {@see DonorRefSource} produces the "what to fetch"
 * list (sourced from `skills.json`, vendor declarations, or a future
 * `skills:add` lockfile) as one of two ref shapes, and this provider
 * turns each into a local directory:
 *
 * - {@see RemoteDonorRef} (URL + ref) → the {@see RemoteFetcher}
 *   resolves it into a local extracted archive ("how to fetch" — HTTP
 *   archive download, full `git clone`, etc.).
 * - {@see DirDonorRef} (a resolved local path, `from: "dir"`) → the
 *   directory is read in place; no fetcher, no cache, no unpacker.
 *
 * From there both shapes share the same tail: this provider treats the
 * directory identically to a Composer-installed package — parses its
 * `composer.json`, runs {@see VendorConfigMapper} against `extra.skills`,
 * and emits the same {@see DonorDiscoveryResult} shape as
 * {@see \LLM\Skills\Discovery\Provider\ComposerProvider}.
 *
 * Each failure mode degrades gracefully, and every one of them lands in
 * {@see DonorDiscoveryResult::$failures} as a {@see SourceFailure} so the
 * runners can name the dropped donor at default verbosity instead of
 * hiding it behind `-v`:
 *
 * - Source empty                       → provider reports `isActive() = false`,
 *                                        discover returns empty (no failures).
 * - Fetcher missing but source non-empty → one failure, no donors.
 * - Per-ref fetch error                 → failure naming the ref, skip ref.
 * - Per-ref composer.json missing /
 *   unreadable / invalid JSON /
 *   non-object / `name` missing /
 *   `extra.skills.source` missing       → failure naming the ref, skip ref.
 * - Per-ref `extra.skills` malformed    → {@see MalformedDonor} entry
 *                                        (the donor exists and is named),
 *                                        skip ref.
 *
 * One bad ref never blocks the rest — same contract as the Composer
 * provider, expressed against a different ecosystem.
 */
final class SourceProvider implements DonorProvider
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly DonorRefSource $source = new NullDonorRefSource(),
        private readonly ?RemoteFetcher $fetcher = null,
        private readonly VendorConfigMapper $vendorMapper = new VendorConfigMapper(),
        private readonly DonorArchiveInspector $inspector = new DonorArchiveInspector(),
    ) {}

    #[\Override]
    public function isActive(Path $projectRoot): bool
    {
        // Cheap config-level check (no ref resolution / no HTTP).
        // {@see DonorRefSource::hasRefs()} answers from `skills.json`
        // directly; iterating `refs()` here would double-up the network
        // traffic with the subsequent `discover()` call.
        return $this->source->hasRefs($projectRoot);
    }

    #[\Override]
    public function discover(Path $projectRoot, ?Path $target = null): DonorDiscoveryResult
    {
        $donors = [];
        /** @var list<SourceFailure> $failures */
        $failures = [];
        $malformed = [];
        /** @var array<non-empty-string, PackageOrigin> $origins */
        $origins = [];

        // Active source but no fetcher wired — one warning is more
        // useful than one-per-ref, since the misconfiguration is global,
        // not per-donor. Dir refs need no fetcher (they read the live
        // directory), so they are still processed in that case.
        $fetcherWarned = false;

        foreach ($this->source->refs($projectRoot) as $ref) {
            if ($ref instanceof DirDonorRef) {
                foreach ($this->resolveDirRef($ref, $target, $failures, $malformed) as $donor) {
                    $donors[] = $donor;
                }
                continue;
            }

            if ($this->fetcher === null) {
                if (!$fetcherWarned) {
                    $failures[] = new SourceFailure(
                        label: $ref->label(),
                        summary: 'no fetcher is configured for remote sources',
                        declaredByPackage: $ref->declaredBy !== [],
                    );
                    $fetcherWarned = true;
                }
                continue;
            }

            try {
                $path = $this->fetcher->fetch($ref);
            } catch (RemoteFetchException $e) {
                $failures[] = new SourceFailure(
                    label: $ref->label(),
                    declaredByPackage: $ref->declaredBy !== [],
                    // The ref matters more than the URL here: a fetch
                    // that 404s on a ref the user pinned by hand is the
                    // common case, and naming it points straight at the
                    // `ref` field in skills.json.
                    summary: 'archive fetch failed for ref ' . $ref->ref,
                    detail: $e->getMessage(),
                );
                continue;
            }

            // A GitHub archive URL names the repository the donor is published from;
            // whether that repository is public is left to whoever needs to know.
            $origin = PackageOrigin::fromUrls([$ref->url], null);
            foreach ($this->buildDonor($ref, $path, $target, $failures, $malformed) as $donor) {
                $donors[] = $donor;
                if ($origin->repository !== null) {
                    $origins[$donor->packageName] = $origin;
                }
            }
        }

        // Pre-fetch failures from the source: unknown-adapter and
        // resolve errors accumulate here while {@see DonorRefSource::refs()}
        // is iterated; the source's contract is to expose them after
        // iteration finishes.
        foreach ($this->source->failures() as $failure) {
            $failures[] = $failure;
        }

        // Nothing this provider reports belongs in the `-v`-only
        // warnings channel: a `sources[]` entry is something the user
        // typed by hand, so every way it can fail is worth a line at
        // default verbosity. Duplicating the failures into `warnings`
        // would just print each one twice under `-v`.
        return new DonorDiscoveryResult(
            donors: $donors,
            warnings: [],
            malformed: $malformed,
            failures: $failures,
            origins: $origins,
        );
    }

    /**
     * Remote refs are external donors, not Composer dependencies of
     * the consumer project, so the `directDependencies` channel
     * (rooted in Composer's `require` / `require-dev` semantics)
     * does not apply. Implicit-trust for `sources[]` entries flows
     * through {@see VendorConfig::$implicitTrust}
     * instead — set in {@see self::discover()} on every donor this
     * provider emits — which the planner checks before consulting
     * the trust list.
     *
     * @psalm-suppress MissingPureAnnotation
     *         the inferred-pure body is incidental; the interface contract is impure
     */
    #[\Override]
    public function directDependencies(Path $projectRoot): array
    {
        return [];
    }

    /**
     * Resolve a `dir` ref into `VendorConfig` rows (one per declared
     * source directory), or an empty list when the directory is absent
     * or not a donor. The "fetch" for a dir ref is
     * simply confirming the directory exists — no download, no cache,
     * no unpacker — and then running the shared inspector against the
     * live directory, exactly as the remote path does against an
     * extracted archive.
     *
     * A missing / non-directory path is graceful degradation, matching
     * a failed remote fetch: a per-entry warning, and the entry is
     * skipped without touching its siblings.
     *
     * @param list<SourceFailure>      $failures  appended to in place
     * @param list<MalformedDonor>     $malformed appended to in place
     *
     * @return list<VendorConfig>
     *
     * @param-out list<SourceFailure>  $failures
     * @param-out list<MalformedDonor> $malformed
     */
    private function resolveDirRef(
        DirDonorRef $ref,
        ?Path $target,
        array &$failures,
        array &$malformed,
    ): array {
        if (!$ref->directory->isDir()) {
            $failures[] = new SourceFailure(
                label: $ref->label(),
                summary: 'directory does not exist',
                detail: (string) $ref->directory,
            );
            return [];
        }

        return $this->buildDonor($ref, $ref->directory, $target, $failures, $malformed);
    }

    /**
     * Resolve a single ref into `VendorConfig` rows (one per declared
     * source directory), or an empty list when the archive cannot be
     * turned into a donor. Accumulates per-ref warnings + malformed
     * entries into the caller's lists.
     *
     * The parse-and-classify step is delegated to the shared
     * {@see DonorArchiveInspector} — the same inspector `skills:add`
     * runs when it fetches the archive, so what the two paths accept as
     * a donor never drifts. This method only turns the inspection into
     * {@see VendorConfig} rows (or a warning):
     *
     * - **Composer-shaped** → hand the name + raw `extra` to the mapper;
     *   a mapper rejection lifts to a {@see MalformedDonor}.
     * - **Bare skill repo** → synthesise a `VendorConfig` from the
     *   auto-discovered skill directories.
     * - **Rejected** → a per-ref failure, no donor.
     *
     * @param list<SourceFailure>      $failures  appended to in place
     * @param list<MalformedDonor>     $malformed appended to in place
     *
     * @return list<VendorConfig>
     *
     * @param-out list<SourceFailure>  $failures
     * @param-out list<MalformedDonor> $malformed
     */
    private function buildDonor(
        RemoteDonorRef|DirDonorRef $ref,
        Path $path,
        ?Path $target,
        array &$failures,
        array &$malformed,
    ): array {
        $inspection = $this->inspector->inspect(
            $path,
            $ref->packageHint,
            $target,
            internalAllowed: $ref instanceof DirDonorRef ? null : ($ref->skillFilter ?? []),
        );

        $rejection = $inspection->rejection;
        if ($rejection !== null) {
            $failures[] = new SourceFailure(
                label: $ref->label(),
                declaredByPackage: $ref instanceof RemoteDonorRef && $ref->declaredBy !== [],
                summary: $this->describeRejection($rejection, $inspection->detail),
            );
            return [];
        }

        if ($inspection->isComposerShaped) {
            /** @var non-empty-string $packageName */
            $packageName = $inspection->packageName;
            try {
                $donors = $this->vendorMapper->fromExtra($packageName, $path, $inspection->extra);
            } catch (MalformedVendorConfig $e) {
                /** @var non-empty-string $reason */
                $reason = \preg_replace('/^Package "[^"]+": /', '', $e->getMessage())
                    ?? $e->getMessage();
                // Reported through `malformed` only, not `failures`: the
                // archive WAS a donor, we know its Composer name, and the
                // consumers already render that channel. Adding a
                // `SourceFailure` for the same event would list it twice.
                $malformed[] = new MalformedDonor(
                    packageName: $e->packageName,
                    reason: $reason,
                    // A bundle a vendor package declares is no entry of the user's.
                    declared: !($ref instanceof RemoteDonorRef) || $ref->declaredBy === [],
                );
                return [];
            }
            return \array_map(fn(VendorConfig $donor): VendorConfig => $this->decorate($donor, $ref), $donors);
        }

        // Bare skill repo. NOTE: `discovered: false` even though the
        // skills were auto-found. The `discovered` flag drives
        // "auto-found locally, opt in via --discovery" semantics — but
        // remote entries are already explicit (the user typed
        // `skills:add`). Treating them as discoverable would show a
        // misleading [discovered] badge and gate them behind a flag they
        // shouldn't need. The explicit skill directories ride on
        // `discoveredSkillDirs` so the enumerator finds them at whatever
        // depth they live.
        /** @var non-empty-string $packageName */
        $packageName = $inspection->packageName;
        /** @var non-empty-string $source */
        $source = $inspection->source;
        return [$this->decorate(
            new VendorConfig(
                packageName: $packageName,
                packageRoot: $path,
                source: $source,
                discoveredSkillDirs: $inspection->discoveredSkillDirs,
                rootSkill: $inspection->isRootSkill,
            ),
            $ref,
        )];
    }

    /**
     * Phrase a {@see DonorArchiveRejection} for a per-ref failure row.
     * The inspector owns the *classification*; the `source <ref>:`
     * framing is added by the caller.
     *
     * @return non-empty-string
     *
     * @psalm-pure
     */
    private function describeRejection(DonorArchiveRejection $rejection, ?string $detail): string
    {
        return match ($rejection) {
            DonorArchiveRejection::ComposerJsonUnreadable =>
                'failed to read composer.json',
            DonorArchiveRejection::ComposerJsonInvalidJson =>
                'composer.json is not valid JSON: ' . ($detail ?? ''),
            DonorArchiveRejection::ComposerJsonNotObject =>
                'composer.json must be a JSON object',
            DonorArchiveRejection::NoDonorShape =>
                'archive ships neither a composer.json with extra.skills.source '
                . 'nor any SKILL.md files — not a donor',
            DonorArchiveRejection::OnlyInstalledCopies =>
                'its only skills are the copies installed in the target ' . ($detail ?? '')
                . ', which do not count as its own',
            DonorArchiveRejection::NoPackageName =>
                'archive ships SKILL.md files but no package name to register it under '
                . '(composer.json missing AND the adapter could not derive a `vendor/repo` identifier)',
        };
    }

    /**
     * Apply the provenance + trust attribution + skill-filter that
     * every remote donor inherits from its `RemoteDonorRef`.
     *
     * @psalm-mutation-free
     */
    private function decorate(VendorConfig $donor, RemoteDonorRef|DirDonorRef $ref): VendorConfig
    {
        $provenance = $ref->provenance ?? 'source';
        $donor = $donor
            ->withProvenance($provenance)
            ->withSkillFilter($ref->skillFilter)
            ->withSourceIdentity($ref->sourceIdentity);

        // A ref declared by an installed vendor package (its
        // `extra.skills.sources`) is third-party input: it inherits the
        // declaring package's trust verdict via `declaredBy` and is
        // never implicit-trusted. Every other `sources[]` entry is
        // something the user typed by hand, so the planner does not
        // consult the trust list for it. The optional skill allowlist
        // carries through to the enumerator via
        // {@see VendorConfig::$skillFilter}; `null` keeps the default
        // "sync every skill" behaviour.
        if ($ref instanceof RemoteDonorRef && $ref->declaredBy !== []) {
            return $donor->withDeclaredBy($ref->declaredBy);
        }

        return $donor->asImplicitlyTrusted();
    }
}
