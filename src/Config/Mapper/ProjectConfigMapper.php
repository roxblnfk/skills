<?php

declare(strict_types=1);

namespace LLM\Skills\Config\Mapper;

use Internal\Path;
use LLM\Skills\Audit\Config\AuditConfigMapper;
use LLM\Skills\Config\DependencyConfig;
use LLM\Skills\Config\Exception\MalformedProjectConfig;
use LLM\Skills\Config\Exception\MalformedSourceEntry;
use LLM\Skills\Config\LayerChanges;
use LLM\Skills\Config\ProjectConfig;
use LLM\Skills\Config\ProjectConfigResolution;
use LLM\Skills\Config\SourceEntry;
use LLM\Skills\Config\TrustedVendors;
use LLM\Skills\Config\VendorPattern;
use LLM\Skills\Discovery\Provider\ProviderId;

/**
 * Maps the consumer project's configuration into a typed
 * {@see ProjectConfig}.
 *
 * Two sources feed this mapper:
 *
 * - **`skills.json`** at the project root, when present. Strict mapping,
 *   loaded via {@see ExternalProjectConfigLoader}; this is the modern
 *   surface the project owns explicitly.
 * - **`extra.skills`** inside `composer.json`. Legacy / fallback
 *   behaviour; lenient (Composer's own `extra` is a free-form area,
 *   so unknown keys are silently ignored).
 *
 * The two are mutually exclusive — see {@see self::forProject()}. When
 * both are present, `skills.json` wins and the inline project keys are
 * collected into {@see ProjectConfigResolution::$ignoredInlineKeys} so
 * the caller can surface a `-v` warning.
 *
 * Whichever of them is in effect, a personal `skills.local.json` at the
 * project root is layered over it — same strict shape, merged by
 * {@see ConfigLayerMerger}.
 *
 * A broken root config is **fatal**: the user owns this file, so loud
 * failure is preferable to silent defaults.
 *
 * Not annotated `@psalm-immutable` because {@see self::forProject()}
 * reads the filesystem via {@see ExternalProjectConfigLoader}. The
 * other methods stay `@psalm-mutation-free` / `@psalm-pure` and are
 * safe to call from inside pure contexts.
 */
final class ProjectConfigMapper
{
    /**
     * Canonical key for the list of explicit donor sources.
     */
    public const SOURCES_KEY = 'sources';

    /**
     * Deprecated alias of {@see self::SOURCES_KEY}, still read everywhere
     * project config is read and auto-migrated by write-mode commands.
     */
    public const DEPRECATED_SOURCES_KEY = 'remote';

    /**
     * Canonical key for per-package-manager dependency config (donor
     * scanning toggles and scoped trust).
     */
    public const DEPENDENCIES_KEY = 'dependencies';

    /**
     * The audit pipeline skills pass before they are installed.
     */
    public const AUDIT_KEY = 'audit';

    /**
     * Legacy keys folded into {@see self::DEPENDENCIES_KEY}, still read
     * everywhere project config is read and auto-migrated by write-mode
     * commands. Any of these present alongside `dependencies` is fatal.
     *
     * @var list<non-empty-string>
     */
    public const DEPRECATED_DEPENDENCY_KEYS = [
        'trusted',
        'trusted-replace',
        'local',
    ];

    /**
     * Project-level keys understood under `extra.skills`. Donor-side
     * keys (`source`, and `sources`, the package's donor address book)
     * are deliberately excluded — they describe the package as a donor,
     * not as a consumer, and must not be flagged as "shadowed" when
     * `skills.json` is in effect.
     *
     * The deprecated `remote` alias and the legacy dependency keys stay
     * in the list so a shadowed inline block still reports them and
     * inline migration can extract them.
     *
     * @var list<non-empty-string>
     */
    public const PROJECT_KEYS = [
        'target',
        'aliases',
        self::DEPENDENCIES_KEY,
        'trusted',
        'trusted-replace',
        'discovery',
        'auto-sync',
        'path-from-root',
        'local',
        'vendor-sources',
        self::DEPRECATED_SOURCES_KEY,
    ];

    /**
     * Project keys read from config files only (`skills.json`,
     * `skills.local.json`). Inline `extra.skills` describes the package
     * to its consumers, so a consumer-side switch there is ignored like
     * any other unknown inline key, and migration leaves it behind.
     * Inline `sources` lists the package's donor sources for its
     * consumers, never what the project itself pulls.
     *
     * @var list<non-empty-string>
     */
    public const SKILLS_JSON_ONLY_KEYS = [
        self::SOURCES_KEY,
        'clean',
        self::AUDIT_KEY,
    ];

    /**
     * Every key `skills.json` is written with, in the order generated
     * files list them.
     *
     * @var list<non-empty-string>
     */
    public const SKILLS_JSON_KEYS = [
        ...self::PROJECT_KEYS,
        ...self::SKILLS_JSON_ONLY_KEYS,
    ];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ExternalProjectConfigLoader $externalLoader = new ExternalProjectConfigLoader(),
        private readonly ConfigLayerMerger $merger = new ConfigLayerMerger(),
    ) {}

    /**
     * Cheap normalisation purely for same-string detection at the config
     * level: forward-slash separators and no trailing slash. Not a path
     * resolver — that's `SyncPlanner`'s job.
     *
     * @psalm-pure
     */
    public static function lexicalNormalise(string $path): string
    {
        return \rtrim(\str_replace('\\', '/', $path), '/');
    }

    /**
     * Comparison key for paths written in different config layers: on
     * top of {@see self::lexicalNormalise()}, empty and `.` segments are
     * dropped, so `./.claude/skills`, `.claude//skills` and
     * `.claude/skills/` all name `.claude/skills`. A leading separator
     * is kept, so an absolute path never matches a relative one.
     *
     * @psalm-pure
     */
    public static function layeredPathKey(string $path): string
    {
        $path = \str_replace('\\', '/', $path);
        $segments = \array_filter(
            \explode('/', $path),
            static fn(string $segment): bool => $segment !== '' && $segment !== '.',
        );

        return (\str_starts_with($path, '/') ? '/' : '') . \implode('/', $segments);
    }

    /**
     * Resolve the project config from its layers.
     *
     * The base layer is `skills.json` when it exists at `$projectRoot`,
     * otherwise the inline `extra.skills` block, otherwise the defaults.
     * An optional personal `skills.local.json` is folded over the base
     * by {@see ConfigLayerMerger}; without a base it acts as the main
     * file.
     *
     * The returned {@see ProjectConfigResolution} bundles the config
     * with the list of inline project keys that were shadowed by
     * `skills.json` (empty unless `skills.json` won and the inline
     * block also carried project keys) and with what the local layer
     * changed. Callers emit notices from those — no IO happens here.
     *
     * @param mixed $extra raw value of the root package's `extra` field
     *
     * @throws MalformedProjectConfig when any layer is malformed, or the layers conflict once merged
     */
    public function forProject(Path $projectRoot, mixed $extra): ProjectConfigResolution
    {
        $external = $this->externalLoader->load($projectRoot);
        if ($external !== null) {
            $mapped = $this->mapSkillsBlock($external, ExternalProjectConfigLoader::FILE_NAME, external: true);
            $ignored = $this->collectIgnoredInlineKeys($extra);
            $base = $external;
        } else {
            $mapped = $this->mapExtra($extra);
            $ignored = [];
            $base = $this->inlineProjectKeys($extra);
        }

        $baseName = $external !== null ? ExternalProjectConfigLoader::FILE_NAME : 'extra.skills';
        $inlineRemote = $external === null && $mapped->usedDeprecatedSourcesKey;

        $local = $this->externalLoader->load($projectRoot, ExternalProjectConfigLoader::LOCAL_FILE_NAME);
        if ($local === null) {
            return new ProjectConfigResolution(
                $mapped->config,
                $ignored,
                $mapped->usedDeprecatedSourcesKey,
                $mapped->usedDeprecatedDependencyKeys,
                deprecatedSourcesKeyInline: $inlineRemote,
            );
        }

        [$config, $changes] = $this->layerLocal(new ConfigLayer($baseName, self::canonicalBase($base)), $local);

        return new ProjectConfigResolution(
            $config,
            $ignored,
            $mapped->usedDeprecatedSourcesKey,
            $mapped->usedDeprecatedDependencyKeys,
            $changes,
            $inlineRemote,
        );
    }

    /**
     * Legacy entry point: map an inline `extra` array directly. Kept
     * for the auto-sync hook (which has no convenient project-root
     * handle) and for unit tests that exercise the inline branch in
     * isolation.
     *
     * @param mixed $extra raw value of root `composer.json` `extra` field
     *
     * @throws MalformedProjectConfig when `extra.skills` is present but invalid
     *
     * @psalm-mutation-free
     */
    public function fromExtra(mixed $extra): ProjectConfig
    {
        return $this->mapExtra($extra)->config;
    }

    /**
     * Render a per-field path for error messages: `extra.skills.target`
     * for the inline source, `skills.json: target` for a config file
     * (the latter uses a colon to keep the file name distinct from a
     * dotted JSON pointer).
     *
     * @param non-empty-string $prefix
     * @param non-empty-string $name
     *
     * @return non-empty-string
     *
     * @psalm-pure
     */
    private static function field(string $prefix, string $name): string
    {
        return \str_ends_with($prefix, '.json')
            ? "{$prefix}: {$name}"
            : "{$prefix}.{$name}";
    }

    /**
     * Bring a base layer onto canonical keys so a layer above it merges
     * key by key: the deprecated `remote` becomes `sources`, and the
     * legacy trust trio folds into `dependencies`. The base was already
     * mapped on its own, so mixing an alias with its canonical key has
     * been rejected by then.
     *
     * @param array<array-key, mixed> $base
     *
     * @return array<array-key, mixed>
     *
     * @psalm-pure
     */
    private static function canonicalBase(array $base): array
    {
        /** @var array<string, mixed> $keyed config objects decode with string keys */
        $keyed = $base;
        $base = ProjectConfigMigrator::renameSourcesInMap($keyed);
        if (!ProjectConfigMigrator::hasLegacyDependencyKeys($base)) {
            return $base;
        }

        $dependencies = ProjectConfigMigrator::foldLegacyDependencies($base);
        foreach (self::DEPRECATED_DEPENDENCY_KEYS as $key) {
            unset($base[$key]);
        }

        // The flat legacy `trusted` list tolerates repeated patterns, the
        // per-manager one does not; the repeats carry no meaning.
        /** @var mixed $composer */
        $composer = $dependencies[ProviderId::COMPOSER] ?? null;
        if (\is_array($composer) && \is_array($composer['trusted'] ?? null)) {
            /** @var array<array-key, mixed> $trusted */
            $trusted = $composer['trusted'];
            $composer['trusted'] = \array_values(\array_unique(\array_filter($trusted, \is_string(...))));
            $dependencies[ProviderId::COMPOSER] = $composer;
        }

        $base[self::DEPENDENCIES_KEY] = $dependencies;

        return $base;
    }

    /**
     * Reject an alias of either layer that equals the effective target —
     * the local one when the local layer sets it, the base one otherwise —
     * naming the file of the alias and the file of the target. Malformed
     * values are skipped; each layer's own validation reports them.
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private static function assertAliasesClearOfTarget(ConfigLayer $base, ConfigLayer $local): void
    {
        $targetLayer = match (true) {
            \array_key_exists('target', $local->values) => $local,
            \array_key_exists('target', $base->values) => $base,
            default => null,
        };
        /** @var mixed $target */
        $target = $targetLayer?->values['target'] ?? ProjectConfig::DEFAULT_TARGET;
        if (!\is_string($target) || $target === '') {
            return;
        }
        $targetField = $targetLayer === null ? 'the default target' : self::field($targetLayer->name, 'target');
        $normalisedTarget = self::layeredPathKey($target);

        foreach ([$base, $local] as $layer) {
            /** @var mixed $aliases */
            $aliases = $layer->values['aliases'] ?? [];
            if (!\is_array($aliases) || !\array_is_list($aliases)) {
                continue;
            }
            /** @var mixed $alias */
            foreach ($aliases as $index => $alias) {
                if (\is_string($alias) && $alias !== '' && self::layeredPathKey($alias) === $normalisedTarget) {
                    throw new MalformedProjectConfig(\sprintf(
                        '%s[%d] (%s) cannot equal %s',
                        self::field($layer->name, 'aliases'),
                        $index,
                        $alias,
                        $targetField,
                    ));
                }
            }
        }
    }

    /**
     * Fold the `skills.local.json` layer over the canonical base and map
     * the result. The local layer is checked and validated on its own
     * first, so its mistakes carry the `skills.local.json:` prefix. An
     * alias in one layer that equals the target set in the other is
     * reported naming the file each side came from.
     *
     * Keys read from config files only ({@see self::SKILLS_JSON_ONLY_KEYS})
     * are honoured in the merged result: an inline base never carries
     * them, so any value present came from a file.
     *
     * @param array<array-key, mixed> $local
     *
     * @return array{ProjectConfig, list<LayerChanges>}
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    private function layerLocal(ConfigLayer $base, array $local): array
    {
        $name = ExternalProjectConfigLoader::LOCAL_FILE_NAME;
        $layer = new ConfigLayer($name, $local);
        $this->merger->assertLayerable($layer);
        self::assertAliasesClearOfTarget($base, $layer);

        // The local layer is validated as if it carried the base's target,
        // the one its aliases end up next to.
        $probe = $local;
        if (!\array_key_exists('target', $probe) && \array_key_exists('target', $base->values)) {
            /** @psalm-suppress MixedAssignment the base target was validated with the base */
            $probe['target'] = $base->values['target'];
        }
        $localSources = $this->mapSkillsBlock($probe, $name, external: true)->config->sources;

        $merged = $this->merger->merge([$base, $layer]);
        $config = $this->mapSkillsBlock($merged->values, $name, external: true)->config;

        // The merged alias list is the base's aliases followed by the ones
        // the local layer added.
        $added = \count($merged->changes[0]->addedAliases ?? []);
        $shared = \count($config->aliases) - $added;
        $origins = [];
        foreach (\array_keys($config->aliases) as $index) {
            $origins[$index] = $index < $shared ? $base->name : $name;
        }
        $targetOrigin = match (true) {
            \array_key_exists('target', $local) => $name,
            \array_key_exists('target', $base->values) => $base->name,
            default => null,
        };
        $config = $config->withOrigins($origins, $targetOrigin);

        $identities = \array_map(static fn(SourceEntry $entry): string => $entry->compositeKey(), $localSources);
        $changes = \array_map(
            static fn(LayerChanges $changes): LayerChanges => $changes->withSourceIdentities($identities),
            $merged->changes,
        );

        return [$config, $changes];
    }

    /**
     * Project keys of the inline `extra.skills` block, as the base layer
     * under `skills.local.json`. Donor-side and unrelated keys stay
     * behind, as do the keys read from config files only and the legacy
     * `remote` pull list, which takes effect only once migrated.
     *
     * @param mixed $extra raw value of root `composer.json` `extra` field, already validated
     *
     * @return array<array-key, mixed>
     *
     * @psalm-pure
     */
    private function inlineProjectKeys(mixed $extra): array
    {
        $skills = \is_array($extra) ? ($extra['skills'] ?? null) : null;
        if (!\is_array($skills)) {
            return [];
        }

        $keys = \array_intersect_key($skills, \array_flip(self::PROJECT_KEYS));
        unset($keys[self::DEPRECATED_SOURCES_KEY]);

        return $keys;
    }

    /**
     * Map an inline `extra` array, keeping the deprecation flag that
     * {@see self::fromExtra()} discards for back-compat. Shared by
     * {@see self::forProject()}'s inline branch.
     *
     * @param mixed $extra raw value of root `composer.json` `extra` field
     *
     * @throws MalformedProjectConfig when `extra.skills` is present but invalid
     *
     * @psalm-mutation-free
     */
    private function mapExtra(mixed $extra): MappedSkillsBlock
    {
        if ($extra === null || $extra === []) {
            return new MappedSkillsBlock(ProjectConfig::default(), false);
        }

        if (!\is_array($extra)) {
            throw new MalformedProjectConfig('Root extra must be an object');
        }

        $skills = $extra['skills'] ?? null;
        if ($skills === null) {
            return new MappedSkillsBlock(ProjectConfig::default(), false);
        }
        if (!\is_array($skills)) {
            throw new MalformedProjectConfig('extra.skills must be an object');
        }

        return $this->mapSkillsBlock($skills, 'extra.skills', external: false);
    }

    /**
     * Per-field validator shared by both inline and external sources.
     * `$prefix` is woven into error messages so the user knows where
     * to look (`extra.skills.target` vs `skills.json: target`).
     *
     * @param array<array-key, mixed> $skills
     * @param non-empty-string $prefix human-readable origin of the block, e.g. `extra.skills` or `skills.json`
     * @param bool $external whether the block comes from a config file, the only place
     *        {@see self::SKILLS_JSON_ONLY_KEYS} are read from
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    private function mapSkillsBlock(array $skills, string $prefix, bool $external): MappedSkillsBlock
    {
        $target = $skills['target'] ?? ProjectConfig::DEFAULT_TARGET;
        if (!\is_string($target) || $target === '') {
            throw new MalformedProjectConfig(
                self::field($prefix, 'target') . ' must be a non-empty string',
            );
        }

        $aliases = $this->mapAliases($skills['aliases'] ?? [], $target, $prefix);

        $discovery = $skills['discovery'] ?? true;
        if (!\is_bool($discovery)) {
            throw new MalformedProjectConfig(
                self::field($prefix, 'discovery') . ' must be a boolean',
            );
        }

        $autoSync = $skills['auto-sync'] ?? true;
        if (!\is_bool($autoSync)) {
            throw new MalformedProjectConfig(
                self::field($prefix, 'auto-sync') . ' must be a boolean',
            );
        }

        $vendorSources = $skills['vendor-sources'] ?? true;
        if (!\is_bool($vendorSources)) {
            throw new MalformedProjectConfig(
                self::field($prefix, 'vendor-sources') . ' must be a boolean',
            );
        }

        $clean = $external && \array_key_exists('clean', $skills) ? $skills['clean'] : false;
        if (!\is_bool($clean)) {
            throw new MalformedProjectConfig(
                self::field($prefix, 'clean') . ' must be a boolean',
            );
        }

        $audit = $external && \array_key_exists(self::AUDIT_KEY, $skills)
            ? (new AuditConfigMapper())->map($skills[self::AUDIT_KEY], self::field($prefix, self::AUDIT_KEY))
            : null;

        $pathFromRoot = $this->mapPathFromRoot($skills['path-from-root'] ?? null, $prefix);

        // `dependencies` is canonical; `trusted`, `trusted-replace` and
        // `local` are the legacy aliases folded into it. Either form is
        // accepted, but mixing them in one block is fatal — the file is
        // ours and strict, so there is no merge or precedence rule.
        $usedDeprecatedDependencyKeys = $this->presentLegacyDependencyKeys($skills);
        if (\array_key_exists(self::DEPENDENCIES_KEY, $skills)) {
            if ($usedDeprecatedDependencyKeys !== []) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s: both "%s" and legacy "%s" are present; keep "%s" only',
                    $prefix,
                    self::DEPENDENCIES_KEY,
                    $usedDeprecatedDependencyKeys[0],
                    self::DEPENDENCIES_KEY,
                ));
            }

            $dependencies = $this->mapDependencies($skills[self::DEPENDENCIES_KEY], $prefix);
            [$trusted, $replace, $managerEnabled] = $this->foldDependencies($dependencies);
            $usedDeprecatedDependencyKeys = [];
        } else {
            $trusted = $this->mapTrusted($skills['trusted'] ?? [], $prefix);
            $replace = $this->mapTrustedReplace($skills['trusted-replace'] ?? false, $prefix);
            $managerEnabled = $this->mapLocal($skills['local'] ?? [], $prefix);
            $dependencies = [];
        }

        // `sources` is canonical; `remote` is the deprecated alias feeding
        // the same validator. Both keys in one block is fatal — the file
        // is ours and strict, so there is no merge or precedence rule.
        // Inline, `sources` is the package's donor address book rather
        // than the project's pull list, so only the legacy `remote` counts.
        $hasSources = $external && \array_key_exists(self::SOURCES_KEY, $skills);
        $usedDeprecatedSourcesKey = \array_key_exists(self::DEPRECATED_SOURCES_KEY, $skills);
        if ($hasSources && $usedDeprecatedSourcesKey) {
            throw new MalformedProjectConfig(\sprintf(
                '%s: both "%s" and "%s" are present; keep "%s" only',
                $prefix,
                self::SOURCES_KEY,
                self::DEPRECATED_SOURCES_KEY,
                self::SOURCES_KEY,
            ));
        }
        $sourcesKey = $usedDeprecatedSourcesKey ? self::DEPRECATED_SOURCES_KEY : self::SOURCES_KEY;
        $sources = $hasSources || $usedDeprecatedSourcesKey
            ? $this->mapSources($skills[$sourcesKey] ?? [], $prefix, $sourcesKey)
            : [];
        // The pull list is read from config files only. An inline `remote`
        // is still validated, so a broken one is never migrated, but it is
        // fetched only once migration has moved it into `skills.json`.
        if (!$external) {
            $sources = [];
        }

        $config = new ProjectConfig(
            target: $target,
            trusted: $trusted,
            trustedReplace: $replace,
            discovery: $discovery,
            aliases: $aliases,
            autoSync: $autoSync,
            pathFromRoot: $pathFromRoot,
            managerEnabled: $managerEnabled,
            sources: $sources,
            dependencies: $dependencies,
            vendorSources: $vendorSources,
            clean: $clean,
            audit: $audit,
        );

        return new MappedSkillsBlock($config, $usedDeprecatedSourcesKey, $usedDeprecatedDependencyKeys);
    }

    /**
     * Validate the optional `path-from-root` value: the project's own
     * location relative to the intended containment root, e.g.
     * `packages/api`. It must be a relative path made of plain segments —
     * absolute paths and `.` / `..` parts are rejected, because the value
     * describes a fixed descent from a real ancestor that the planner
     * verifies against the actual project location, not a path to walk.
     *
     * @param non-empty-string $prefix
     *
     * @return non-empty-string|null
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private function mapPathFromRoot(mixed $raw, string $prefix): ?string
    {
        if ($raw === null) {
            return null;
        }

        $field = self::field($prefix, 'path-from-root');
        if (!\is_string($raw) || $raw === '') {
            throw new MalformedProjectConfig($field . ' must be a non-empty string');
        }

        // Reject absolute values — path-from-root is a descent below an
        // ancestor, not a root. Checked lexically (leading separator, or a
        // Windows drive-letter prefix); a pure validator cannot use the
        // Internal\Path value object.
        if (
            $raw[0] === '/'
            || $raw[0] === '\\'
            || (\strlen($raw) >= 2 && \ctype_alpha($raw[0]) && $raw[1] === ':')
        ) {
            throw new MalformedProjectConfig(
                $field . ' must be a relative path (the project location below the root), not absolute',
            );
        }

        foreach (\preg_split('#[/\\\\]#', $raw) ?: [] as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new MalformedProjectConfig(
                    $field . ' must contain only plain path segments (no empty, "." or ".." parts)',
                );
            }
        }

        return $raw;
    }

    /**
     * Names of the legacy dependency keys (`trusted`, `trusted-replace`,
     * `local`) present in the block, in canonical order. Used both to
     * detect illegal mixing with `dependencies` and to record which
     * aliases the block relied on for the deprecation notice.
     *
     * @param array<array-key, mixed> $skills
     *
     * @return list<non-empty-string>
     *
     * @psalm-pure
     */
    private function presentLegacyDependencyKeys(array $skills): array
    {
        $present = [];
        foreach (self::DEPRECATED_DEPENDENCY_KEYS as $key) {
            if (\array_key_exists($key, $skills)) {
                $present[] = $key;
            }
        }

        return $present;
    }

    /**
     * Validate the `trusted-replace` toggle. Shared by the legacy flat
     * form and, indirectly, the per-manager object form.
     *
     * @param non-empty-string $prefix
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private function mapTrustedReplace(mixed $raw, string $prefix): bool
    {
        if (!\is_bool($raw)) {
            throw new MalformedProjectConfig(
                self::field($prefix, 'trusted-replace') . ' must be a boolean',
            );
        }

        return $raw;
    }

    /**
     * Parse the `dependencies` block: a map of package-manager id to a
     * bool toggle or a per-manager object. Each key must be a known
     * package manager ({@see ProviderId::MANAGER_IDS}).
     *
     * @param non-empty-string $prefix
     *
     * @return array<non-empty-string, DependencyConfig>
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    private function mapDependencies(mixed $raw, string $prefix): array
    {
        if ($raw === [] || $raw === null) {
            return [];
        }
        if (!\is_array($raw) || \array_is_list($raw)) {
            throw new MalformedProjectConfig(
                self::field($prefix, self::DEPENDENCIES_KEY)
                . ' must be a map of package-manager id to boolean or object',
            );
        }

        $out = [];
        /** @var mixed $value */
        foreach ($raw as $id => $value) {
            if (!\is_string($id) || $id === '') {
                throw new MalformedProjectConfig(
                    self::field($prefix, self::DEPENDENCIES_KEY) . ' keys must be non-empty strings',
                );
            }
            if (!ProviderId::isKnownManager($id)) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s.%s is not a known package manager (known: %s)',
                    self::field($prefix, self::DEPENDENCIES_KEY),
                    $id,
                    \implode(', ', ProviderId::MANAGER_IDS),
                ));
            }
            $out[$id] = $this->mapDependencyEntry($value, $id, $prefix);
        }

        return $out;
    }

    /**
     * Parse one `dependencies` entry. `true` / `false` are shorthand for
     * `{ "enabled": <bool> }`; an object carries `enabled`, `trusted` and
     * `trusted-replace`, all optional. Unknown object fields are fatal —
     * the structure is ours and strict.
     *
     * @param non-empty-string $id already-validated package-manager id
     * @param non-empty-string $prefix
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    private function mapDependencyEntry(mixed $raw, string $id, string $prefix): DependencyConfig
    {
        $field = self::field($prefix, self::DEPENDENCIES_KEY) . '.' . $id;

        if (\is_bool($raw)) {
            return new DependencyConfig(enabled: $raw, trusted: [], trustedReplace: false);
        }

        if (!\is_array($raw) || \array_is_list($raw)) {
            throw new MalformedProjectConfig($field . ' must be a boolean or an object');
        }

        foreach ($raw as $key => $_value) {
            if ($key !== 'enabled' && $key !== 'trusted' && $key !== 'trusted-replace') {
                throw new MalformedProjectConfig(\sprintf(
                    '%s has unknown field "%s"; allowed fields: enabled, trusted, trusted-replace',
                    $field,
                    (string) $key,
                ));
            }
        }

        // `enabled` absent stays null so the caller can fall back to the
        // per-manager default — configuring `trusted` never enables a
        // manager implicitly.
        $enabled = $raw['enabled'] ?? null;
        if ($enabled !== null && !\is_bool($enabled)) {
            throw new MalformedProjectConfig($field . '.enabled must be a boolean');
        }

        $replace = $raw['trusted-replace'] ?? false;
        if (!\is_bool($replace)) {
            throw new MalformedProjectConfig($field . '.trusted-replace must be a boolean');
        }

        $trusted = $this->mapDependencyTrusted($raw['trusted'] ?? [], $id, $field);

        return new DependencyConfig(enabled: $enabled, trusted: $trusted, trustedReplace: $replace);
    }

    /**
     * Validate a per-manager `trusted` list. Composer patterns go through
     * the {@see VendorPattern} grammar exactly like the flat `trusted`
     * list; npm/go patterns validate structurally only (non-empty
     * strings) — their grammars reject npm/go names by design and are
     * enforced when the providers land. Duplicates are fatal for every
     * manager. Patterns are stored raw regardless of manager.
     *
     * @param non-empty-string $id already-validated package-manager id
     * @param non-empty-string $field error-message prefix, e.g. `skills.json: dependencies.npm`
     *
     * @return list<non-empty-string>
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    private function mapDependencyTrusted(mixed $raw, string $id, string $field): array
    {
        if (!\is_array($raw) || !\array_is_list($raw)) {
            throw new MalformedProjectConfig($field . '.trusted must be a list of patterns');
        }

        $isComposer = $id === ProviderId::COMPOSER;
        $out = [];
        $seen = [];
        /** @var int $index */
        foreach ($raw as $index => $value) {
            if (!\is_string($value) || $value === '') {
                throw new MalformedProjectConfig(\sprintf(
                    '%s.trusted[%d] must be a non-empty string',
                    $field,
                    $index,
                ));
            }

            if ($isComposer) {
                try {
                    VendorPattern::fromString($value);
                } catch (\InvalidArgumentException $e) {
                    throw new MalformedProjectConfig(\sprintf(
                        '%s.trusted[%d]: %s',
                        $field,
                        $index,
                        $e->getMessage(),
                    ));
                }
            }

            if (isset($seen[$value])) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s.trusted[%d] (%s) duplicates an earlier entry',
                    $field,
                    $index,
                    $value,
                ));
            }
            $seen[$value] = true;
            $out[] = $value;
        }

        return $out;
    }

    /**
     * Fold the parsed per-manager block into the flat runtime fields
     * {@see ProjectConfig} still exposes: every manager's resolved
     * `enabled` populates the `managerEnabled` toggle map, and the
     * `composer` entry (the only manager with a live provider) drives
     * `trusted` and `trustedReplace`.
     *
     * @param array<non-empty-string, DependencyConfig> $dependencies
     *
     * @return array{TrustedVendors, bool, array<non-empty-string, bool>}
     *
     * @psalm-mutation-free
     */
    private function foldDependencies(array $dependencies): array
    {
        $managerEnabled = [];
        foreach ($dependencies as $id => $config) {
            $managerEnabled[$id] = $config->isEnabled($id);
        }

        $composer = $dependencies[ProviderId::COMPOSER] ?? null;
        $trusted = $composer?->trustedVendors() ?? TrustedVendors::empty();
        $replace = $composer?->trustedReplace ?? false;

        return [$trusted, $replace, $managerEnabled];
    }

    /**
     * Parse and validate the `local` block. Each key must be a known
     * package-manager id ({@see ProviderId::MANAGER_IDS}); each value
     * must be a boolean. The result is a sparse map — unspecified ids
     * fall back to {@see ProjectConfig::isManagerEnabled()}'s per-manager
     * default.
     *
     * @param non-empty-string $prefix
     *
     * @return array<non-empty-string, bool>
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private function mapLocal(mixed $raw, string $prefix): array
    {
        if ($raw === [] || $raw === null) {
            return [];
        }
        if (!\is_array($raw) || \array_is_list($raw)) {
            throw new MalformedProjectConfig(
                self::field($prefix, 'local') . ' must be a map of provider-id to boolean',
            );
        }

        $out = [];
        /** @var mixed $value */
        foreach ($raw as $id => $value) {
            if (!\is_string($id) || $id === '') {
                throw new MalformedProjectConfig(
                    self::field($prefix, 'local') . ' keys must be non-empty strings',
                );
            }
            if (!ProviderId::isKnownManager($id)) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s.%s is not a known package manager (known: %s)',
                    self::field($prefix, 'local'),
                    $id,
                    \implode(', ', ProviderId::MANAGER_IDS),
                ));
            }
            if (!\is_bool($value)) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s.%s must be a boolean',
                    self::field($prefix, 'local'),
                    $id,
                ));
            }
            $out[$id] = $value;
        }

        return $out;
    }

    /**
     * Parse and validate the `sources[]` list. Each entry is structurally
     * an object with a mandatory `from` (adapter id), an identifier
     * matching the adapter kind (`path` for dir, `url` for URL-only,
     * `package` otherwise), and optional `host` / `ref` plus
     * adapter-specific extras. Composite uniqueness on
     * `(from, host, path|package|url)` is enforced inside this method so
     * the caller does not have to.
     *
     * @param non-empty-string $prefix
     * @param non-empty-string $key config key the list was read from (`sources` or its
     *        deprecated `remote` alias), woven into error messages so the user sees the
     *        key they actually wrote
     *
     * @return list<SourceEntry>
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    private function mapSources(mixed $raw, string $prefix, string $key): array
    {
        $field = self::field($prefix, $key);

        try {
            $entries = SourceEntryMapper::mapList($raw, $field);
        } catch (MalformedSourceEntry $e) {
            throw new MalformedProjectConfig($e->reason);
        }

        // `self.version` binds a ref to the installed version of the
        // package that declares the entry — meaningful only inside a
        // vendor package's `extra.skills.sources`. Project config has no
        // declaring package to bind to, so the alias is a load-time
        // error here rather than a literal ref that would 404 at the
        // archive endpoint.
        foreach ($entries as $index => $entry) {
            if ($entry->ref === SourceEntry::SELF_VERSION) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s[%d].ref "%s" is only supported in a vendor package\'s extra.skills.sources',
                    $field,
                    $index,
                    SourceEntry::SELF_VERSION,
                ));
            }
        }

        return $entries;
    }

    /**
     * Validate and return the `aliases` list. Each entry must be a non-empty
     * string. After light lexical normalisation (separator unification,
     * trailing-slash strip) no alias may equal `$target`, and no two aliases
     * may collide.
     *
     * Resolution against the project root happens later in
     * {@see \LLM\Skills\Sync\SyncPlanner}; this method only catches the
     * obvious raw-string mistakes. The planner runs a second pass against
     * fully resolved absolute paths, which catches cases like
     * `./.claude/skills` vs `.claude/skills` after both join the project root.
     *
     * @param non-empty-string $target the already-validated target path; used to forbid
     *         `target == alias` configurations up front
     * @param non-empty-string $prefix
     *
     * @return list<non-empty-string>
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-pure
     */
    private function mapAliases(mixed $raw, string $target, string $prefix): array
    {
        if ($raw === []) {
            return [];
        }
        if (!\is_array($raw) || !\array_is_list($raw)) {
            throw new MalformedProjectConfig(
                self::field($prefix, 'aliases') . ' must be a list of non-empty strings',
            );
        }

        $normalisedTarget = self::lexicalNormalise($target);

        $out = [];
        $seen = [];
        /** @var int $index */
        foreach ($raw as $index => $value) {
            if (!\is_string($value) || $value === '') {
                throw new MalformedProjectConfig(\sprintf(
                    '%s[%d] must be a non-empty string',
                    self::field($prefix, 'aliases'),
                    $index,
                ));
            }

            $normalised = self::lexicalNormalise($value);
            if ($normalised === $normalisedTarget) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s[%d] (%s) cannot equal %s',
                    self::field($prefix, 'aliases'),
                    $index,
                    $value,
                    self::field($prefix, 'target'),
                ));
            }
            if (isset($seen[$normalised])) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s[%d] (%s) duplicates an earlier entry',
                    self::field($prefix, 'aliases'),
                    $index,
                    $value,
                ));
            }
            $seen[$normalised] = true;
            $out[] = $value;
        }

        return $out;
    }

    /**
     * @param non-empty-string $prefix
     *
     * @throws MalformedProjectConfig
     *
     * @psalm-mutation-free
     */
    private function mapTrusted(mixed $raw, string $prefix): TrustedVendors
    {
        if (!\is_array($raw)) {
            throw new MalformedProjectConfig(
                self::field($prefix, 'trusted') . ' must be a list of patterns',
            );
        }

        $patterns = [];
        /** @var int|string $index */
        foreach ($raw as $index => $value) {
            if (!\is_string($value) || $value === '') {
                throw new MalformedProjectConfig(\sprintf(
                    '%s[%s] must be a non-empty string',
                    self::field($prefix, 'trusted'),
                    $index,
                ));
            }

            try {
                $patterns[] = VendorPattern::fromString($value);
            } catch (\InvalidArgumentException $e) {
                throw new MalformedProjectConfig(\sprintf(
                    '%s[%s]: %s',
                    self::field($prefix, 'trusted'),
                    $index,
                    $e->getMessage(),
                ));
            }
        }

        return new TrustedVendors($patterns);
    }

    /**
     * Pick the project-level keys that exist under `extra.skills` so the
     * caller can warn about them being shadowed by `skills.json`.
     * Donor-side keys (`source`) are deliberately not included — they
     * remain meaningful even when `skills.json` drives the project
     * config, because the same package may also be a donor.
     *
     * @return list<non-empty-string>
     *
     * @psalm-pure
     */
    private function collectIgnoredInlineKeys(mixed $extra): array
    {
        if (!\is_array($extra)) {
            return [];
        }
        $skills = $extra['skills'] ?? null;
        if (!\is_array($skills)) {
            return [];
        }

        $present = [];
        foreach (self::PROJECT_KEYS as $key) {
            if (\array_key_exists($key, $skills)) {
                $present[] = $key;
            }
        }

        return $present;
    }
}
