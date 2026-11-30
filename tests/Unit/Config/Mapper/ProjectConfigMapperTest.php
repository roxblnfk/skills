<?php

declare(strict_types=1);

namespace LLM\Skills\Tests\Unit\Config\Mapper;

use Internal\Path;
use LLM\Skills\Audit\Config\ExcludeRule;
use LLM\Skills\Audit\Config\StepConfig;
use LLM\Skills\Audit\VerdictStatus;
use LLM\Skills\Config\Exception\MalformedProjectConfig;
use LLM\Skills\Config\Mapper\ProjectConfigMapper;
use LLM\Skills\Config\ProjectConfig;
use LLM\Skills\Tests\Testo\Filesystem;
use Testo\Assert;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
final class ProjectConfigMapperTest
{
    private string $tmp;

    #[BeforeTest]
    public function setUpTmp(): void
    {
        $this->tmp = \sys_get_temp_dir() . '/llm-skills-mapper-' . \bin2hex(\random_bytes(6));
        \mkdir($this->tmp, 0o777, true);
    }

    #[AfterTest]
    public function tearDownTmp(): void
    {
        Filesystem::removeRecursive($this->tmp);
    }

    public function nullExtraYieldsDefaults(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(null);

        Assert::same($cfg->target, ProjectConfig::DEFAULT_TARGET);
        Assert::same($cfg->trustedReplace, false);
        Assert::same($cfg->trusted->patterns, []);
    }

    public function emptyArrayExtraYieldsDefaults(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([]);

        Assert::same($cfg->target, ProjectConfig::DEFAULT_TARGET);
    }

    public function missingSkillsBlockYieldsDefaults(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['unrelated' => 'value']);

        Assert::same($cfg->target, ProjectConfig::DEFAULT_TARGET);
        Assert::same($cfg->trusted->patterns, []);
    }

    public function mapsFullValidConfig(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'target' => 'custom/skills',
                'trusted' => ['acme/*', 'foo/bar'],
                'trusted-replace' => true,
            ],
        ]);

        Assert::same($cfg->target, 'custom/skills');
        Assert::same($cfg->trustedReplace, true);
        Assert::same(\count($cfg->trusted->patterns), 2);
        Assert::true($cfg->trusted->trusts('acme/anything'));
        Assert::true($cfg->trusted->trusts('foo/bar'));
        Assert::false($cfg->trusted->trusts('foo/baz'));
    }

    public function defaultsWhenSkillsBlockIsEmpty(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => []]);

        Assert::same($cfg->target, ProjectConfig::DEFAULT_TARGET);
        Assert::same($cfg->trustedReplace, false);
        Assert::same($cfg->trusted->patterns, []);
    }

    public function nonArrayRootExtraThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class);

        (new ProjectConfigMapper())->fromExtra('not-an-array');
    }

    public function skillsBlockWrongTypeThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills');

        (new ProjectConfigMapper())->fromExtra(['skills' => 'string']);
    }

    public function targetEmptyStringThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.target');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['target' => '']]);
    }

    public function targetNonStringThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.target');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['target' => 42]]);
    }

    public function trustedNotAListThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.trusted');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['trusted' => 'acme/*']]);
    }

    public function trustedEmptyStringEntryThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.trusted');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['trusted' => ['']]]);
    }

    public function trustedNonStringEntryThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.trusted');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['trusted' => [42]]]);
    }

    public function trustedBareVendorPatternThrows(): void
    {
        // Bare `vendor` (no slash) is ambiguous and rejected.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.trusted');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['trusted' => ['acme']]]);
    }

    public function trustedReplaceNonBoolThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.trusted-replace');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['trusted-replace' => 'yes']]);
    }

    public function discoveryDefaultsToTrue(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => []]);

        Assert::same($cfg->discovery, true);
    }

    public function discoveryIsMappedWhenFalse(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => ['discovery' => false]]);

        Assert::same($cfg->discovery, false);
    }

    public function discoveryIsMappedWhenTrue(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => ['discovery' => true]]);

        Assert::same($cfg->discovery, true);
    }

    public function discoveryIsMappedWhenExplicitlyFalse(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => ['discovery' => false]]);

        Assert::same($cfg->discovery, false);
    }

    public function discoveryNonBoolThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.discovery');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['discovery' => 'yes']]);
    }

    public function aliasesDefaultToEmptyListWhenAbsent(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => ['target' => 'custom/skills']]);

        Assert::same($cfg->aliases, []);
    }

    public function aliasesDefaultToEmptyListWhenExplicitEmpty(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => ['aliases' => []]]);

        Assert::same($cfg->aliases, []);
    }

    public function mapsAliasesAsConfigured(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'target' => '.agents/skills',
                'aliases' => ['.claude/skills', '.cursor/skills'],
            ],
        ]);

        Assert::same($cfg->aliases, ['.claude/skills', '.cursor/skills']);
    }

    public function aliasesNotAListThrows(): void
    {
        // Associative arrays are rejected — `aliases` is a list-shape only,
        // any keys other than 0..N break the contract.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.aliases');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['aliases' => ['one' => '.claude/skills']],
        ]);
    }

    public function aliasesScalarThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.aliases');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['aliases' => '.claude/skills']]);
    }

    public function aliasesNonStringEntryThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.aliases');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['aliases' => [42]]]);
    }

    public function aliasesEmptyStringEntryThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.aliases');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['aliases' => ['']]]);
    }

    public function aliasEqualToTargetThrows(): void
    {
        // An alias of itself is nonsense — caught lexically up front so
        // misconfigurations never reach the planner.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('cannot equal extra.skills.target');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'target' => '.agents/skills',
                'aliases' => ['.agents/skills'],
            ],
        ]);
    }

    public function aliasEqualToTargetIsDetectedAfterLexicalNormalisation(): void
    {
        // Backslash vs forward slash and trailing-slash variants must not
        // sneak past the equality check.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('cannot equal extra.skills.target');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'target' => '.agents/skills',
                'aliases' => ['.agents\\skills/'],
            ],
        ]);
    }

    public function duplicateAliasesThrow(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('duplicates an earlier entry');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'aliases' => ['.claude/skills', '.claude/skills'],
            ],
        ]);
    }

    public function autoSyncDefaultsToTrue(): void
    {
        // Default flipped to true so most projects get the
        // post-install/update freshness behaviour without ceremony.
        // Projects with stricter CI policies opt out via
        // `auto-sync: false`.
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => []]);

        Assert::same($cfg->autoSync, true);
    }

    public function autoSyncIsMappedWhenTrue(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => ['auto-sync' => true]]);

        Assert::same($cfg->autoSync, true);
    }

    public function autoSyncIsMappedWhenExplicitlyFalse(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => ['auto-sync' => false]]);

        Assert::same($cfg->autoSync, false);
    }

    public function autoSyncNonBoolThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.auto-sync');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['auto-sync' => 'yes']]);
    }

    public function pathFromRootDefaultsToNull(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => []]);

        Assert::same($cfg->pathFromRoot, null);
    }

    public function pathFromRootIsMappedWhenSet(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => ['path-from-root' => 'packages/api']]);

        Assert::same($cfg->pathFromRoot, 'packages/api');
    }

    public function pathFromRootNonStringThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.path-from-root');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['path-from-root' => true]]);
    }

    public function pathFromRootAbsoluteThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('must be a relative path');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['path-from-root' => '/abs/api']]);
    }

    public function pathFromRootWithDotDotSegmentThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('plain path segments');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['path-from-root' => '../api']]);
    }

    public function pathFromRootOfPureDotDotAscentThrows(): void
    {
        // path-from-root is a *descent* (where the project sits below the
        // root), not an ascent. A migrating-from-external-target value like
        // `../..` is meaningless here and must be rejected — to climb two
        // levels you declare a two-segment suffix (e.g. `packages/api`).
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('plain path segments');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['path-from-root' => '../..']]);
    }

    public function pathFromRootOfSingleDotThrows(): void
    {
        // "." would otherwise be joined back onto the project root and
        // collapse to it, yielding a no-op suffix. It is a "." segment, so
        // the validator rejects it outright.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('plain path segments');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['path-from-root' => '.']]);
    }

    // ── forProject(): decision tree between skills.json and inline ──────

    public function forProjectFallsBackToInlineWhenSkillsJsonAbsent(): void
    {
        // No skills.json in $tmp; the mapper must use the inline block
        // exactly as fromExtra() would, and report no shadowed keys.
        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['target' => 'inline/skills']],
        );

        Assert::same($resolution->config->target, 'inline/skills');
        Assert::same($resolution->ignoredInlineKeys, []);
    }

    public function forProjectLoadsSkillsJsonWhenPresent(): void
    {
        $this->writeSkillsJson(['target' => 'external/skills']);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['target' => 'inline/skills']],
        );

        Assert::same(
            $resolution->config->target,
            'external/skills',
            'skills.json must win when both sources are present',
        );
    }

    public function forProjectListsShadowedInlineProjectKeys(): void
    {
        // skills.json is present, so inline project keys are shadowed.
        // The caller surfaces this list under -v.
        $this->writeSkillsJson(['target' => 'external/skills']);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => [
                'target' => 'inline/skills',
                'aliases' => ['.claude/skills'],
                'auto-sync' => true,
            ]],
        );

        Assert::same($resolution->ignoredInlineKeys, ['target', 'aliases', 'auto-sync']);
    }

    public function forProjectDoesNotListSourceAsShadowed(): void
    {
        // `source` is a donor-side key — the same root package may
        // legitimately ship its own skills via `source` while also
        // being a consumer via skills.json. The warning must not
        // accuse `source` of being shadowed.
        $this->writeSkillsJson(['target' => 'external/skills']);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => [
                'source' => 'resources/skills',
                'target' => 'inline/skills',
            ]],
        );

        Assert::same(
            $resolution->ignoredInlineKeys,
            ['target'],
            'source is a donor key and must not appear in the shadowed-keys list',
        );
    }

    public function forProjectEmitsEmptyShadowedListWhenInlineHasOnlyDonorKey(): void
    {
        // skills.json + inline `source` only → nothing is shadowed,
        // because no project-level inline key competes with it.
        $this->writeSkillsJson(['target' => 'external/skills']);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['source' => 'resources/skills']],
        );

        Assert::same($resolution->ignoredInlineKeys, []);
    }

    public function forProjectPropagatesExternalErrors(): void
    {
        \file_put_contents($this->tmp . '/skills.json', '{ bad json');

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json:');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectWithMissingSkillsJsonAndNullExtraReturnsDefaults(): void
    {
        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->config->target, ProjectConfig::DEFAULT_TARGET);
        Assert::same($resolution->ignoredInlineKeys, []);
    }

    // ── local toggles ──────────────────────────────────────────────────

    public function localDefaultsToEmptyMap(): void
    {
        // Sparse storage: an absent `local` block means "every provider
        // uses its per-provider default" — codified by
        // ProjectConfig::isManagerEnabled() rather than by filling the
        // map up front.
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => []]);

        Assert::same($cfg->managerEnabled, []);
        Assert::true($cfg->isManagerEnabled('composer'));
        Assert::false($cfg->isManagerEnabled('npm'));
    }

    public function localCanDisableComposer(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['local' => ['composer' => false]],
        ]);

        Assert::same($cfg->managerEnabled, ['composer' => false]);
        Assert::false($cfg->isManagerEnabled('composer'));
    }

    public function localUnknownIdThrows(): void
    {
        // Typos must surface as load-time errors — silent ignore would
        // make `loc.composer: false` look like it worked.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('known package manager');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['local' => ['githubz' => true]],
        ]);
    }

    public function localNonBoolValueThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.local.composer');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['local' => ['composer' => 'yes']],
        ]);
    }

    public function localAsListThrows(): void
    {
        // `local` is a map, not a list — `["composer"]` is wrong shape.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('map of provider-id to boolean');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['local' => ['composer']],
        ]);
    }

    // ── remote entries ─────────────────────────────────────────────────

    public function remoteDefaultsToEmptyList(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra(['skills' => []]);

        Assert::same($cfg->sources, []);
    }

    public function remotePackageAdapterParses(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'remote' => [
                    ['from' => 'github', 'package' => 'acme/skills', 'ref' => '^1.0'],
                ],
            ],
        ]);

        Assert::count($cfg->sources, 1);
        $entry = $cfg->sources[0];
        Assert::same($entry->from, 'github');
        Assert::same($entry->package, 'acme/skills');
        Assert::same($entry->ref, '^1.0');
        Assert::same($entry->url, null);
        Assert::same($entry->host, null);
    }

    public function remoteHostFieldIsPreserved(): void
    {
        // `host` lets users hit GitHub Enterprise / self-hosted GitLab
        // without a new adapter — the same `from` value plus a custom
        // host is enough.
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'remote' => [
                    [
                        'from' => 'github',
                        'package' => 'team/skills',
                        'host' => 'https://github.corp.example.com',
                    ],
                ],
            ],
        ]);

        Assert::same($cfg->sources[0]->host, 'https://github.corp.example.com');
    }

    public function remoteUrlAdapterParses(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'remote' => [
                    ['from' => 'zip', 'url' => 'https://example.com/x.zip', 'sha256' => 'abc'],
                ],
            ],
        ]);

        Assert::count($cfg->sources, 1);
        $entry = $cfg->sources[0];
        Assert::same($entry->from, 'zip');
        Assert::same($entry->url, 'https://example.com/x.zip');
        Assert::same($entry->package, null);
        Assert::same($entry->extras, ['sha256' => 'abc']);
    }

    public function remoteUnknownAdapterThrows(): void
    {
        // the `from` vocabulary is a locked set; unknown values must fail
        // at load so a typo never reaches the fetcher (which would
        // otherwise give a less helpful error).
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('not a known source adapter');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [['from' => 'mystery', 'package' => 'acme/x']],
            ],
        ]);
    }

    public function remotePackageRequiredForNameBasedAdapter(): void
    {
        // A `github` entry must use `package`, not `url`.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('package is required');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [['from' => 'github', 'url' => 'https://github.com/acme/x']],
            ],
        ]);
    }

    public function remoteUrlNotAllowedForNameBasedAdapter(): void
    {
        // Conversely, a `github` entry must NOT carry `url`.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('url is not allowed');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [[
                    'from' => 'github',
                    'package' => 'acme/x',
                    'url' => 'https://github.com/acme/x',
                ]],
            ],
        ]);
    }

    public function remoteUrlRequiredForUrlOnlyAdapter(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('url is required');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [['from' => 'zip', 'package' => 'acme/x']],
            ],
        ]);
    }

    public function remotePackageNotAllowedForUrlOnlyAdapter(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('package is not allowed');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [[
                    'from' => 'zip',
                    'url' => 'https://example.com/x.zip',
                    'package' => 'acme/x',
                ]],
            ],
        ]);
    }

    public function remoteDuplicateCompositeKeyThrows(): void
    {
        // Same (from, host, package) triplet ⇒ ambiguous fetch target.
        // We surface it as schema error rather than picking one silently
        // — `skills:add`-style upsert is a separate code path, not part
        // of the mapper.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('duplicates an earlier entry');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [
                    ['from' => 'github', 'package' => 'acme/x'],
                    ['from' => 'github', 'package' => 'acme/x', 'ref' => '^1.0'],
                ],
            ],
        ]);
    }

    public function remoteSameNameWithDifferentHostsCoexist(): void
    {
        // GitHub.com `acme/x` vs corp-GHE `acme/x` are different
        // donors. The composite key includes `host`, so the mapper
        // accepts both.
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'remote' => [
                    ['from' => 'github', 'package' => 'acme/x'],
                    ['from' => 'github', 'package' => 'acme/x', 'host' => 'https://github.corp.example.com'],
                ],
            ],
        ]);

        Assert::count($cfg->sources, 2);
    }

    public function remoteSkillsAllowlistIsParsed(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'remote' => [
                    [
                        'from' => 'github',
                        'package' => 'acme/skills',
                        'skills' => ['code-review', 'refactor'],
                    ],
                ],
            ],
        ]);

        Assert::same($cfg->sources[0]->skills, ['code-review', 'refactor']);
    }

    public function remoteWithoutSkillsKeyDefaultsToNull(): void
    {
        // Absent `skills` key means "sync every skill the donor ships"
        // — represented as `null`, not as an empty list.
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [
                    ['from' => 'github', 'package' => 'acme/skills'],
                ],
            ],
        ]);

        Assert::same($cfg->sources[0]->skills, null);
    }

    public function remoteSkillsAcceptsEmptyList(): void
    {
        // An empty `skills` list is a deliberate "no skills from this
        // donor" state — the entry stays registered but pulls nothing.
        // Distinct from omitting the key entirely, which keeps the
        // legacy "sync every skill" default.
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'remote' => [
                    ['from' => 'github', 'package' => 'acme/skills', 'skills' => []],
                ],
            ],
        ]);

        Assert::same($cfg->sources[0]->skills, []);
    }

    public function remoteSkillsMustBeAList(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('list of skill names');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [
                    ['from' => 'github', 'package' => 'acme/skills', 'skills' => ['name' => true]],
                ],
            ],
        ]);
    }

    public function remoteSkillsRejectsNonStringElement(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('non-empty string');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [
                    ['from' => 'github', 'package' => 'acme/skills', 'skills' => ['ok', '']],
                ],
            ],
        ]);
    }

    public function remoteSkillsKeyIsNotSweptIntoExtras(): void
    {
        // collectExtras must skip `skills` — otherwise it would end up
        // duplicated in both VendorEntry::skills and ::extras.
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'remote' => [
                    [
                        'from' => 'github',
                        'package' => 'acme/skills',
                        'skills' => ['hello'],
                    ],
                ],
            ],
        ]);

        Assert::same($cfg->sources[0]->skills, ['hello']);
        Assert::same($cfg->sources[0]->extras, []);
    }

    public function remoteAsObjectThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('list of objects');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['remote' => ['github' => 'acme/x']],
        ]);
    }

    public function SourceEntryAsScalarThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('must be an object');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['remote' => ['github:acme/x']],
        ]);
    }

    public function remoteRefEmptyStringThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('ref must be a non-empty string');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [['from' => 'github', 'package' => 'acme/x', 'ref' => '']],
            ],
        ]);
    }

    // ── sources: canonical key, `remote` as deprecated alias ────────────

    public function sourcesPackageAdapterParsesLikeRemote(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'sources' => [
                    ['from' => 'github', 'package' => 'acme/skills', 'ref' => '^1.0'],
                ],
            ],
        ]);

        Assert::count($cfg->sources, 1);
        $entry = $cfg->sources[0];
        Assert::same($entry->from, 'github');
        Assert::same($entry->package, 'acme/skills');
        Assert::same($entry->ref, '^1.0');
    }

    public function sourcesUrlAdapterParsesLikeRemote(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'sources' => [
                    ['from' => 'zip', 'url' => 'https://example.com/x.zip', 'sha256' => 'abc'],
                ],
            ],
        ]);

        Assert::count($cfg->sources, 1);
        $entry = $cfg->sources[0];
        Assert::same($entry->from, 'zip');
        Assert::same($entry->url, 'https://example.com/x.zip');
        Assert::same($entry->extras, ['sha256' => 'abc']);
    }

    public function inlineSourcesAreNotTheProjectPullList(): void
    {
        // Inline `sources` is the package's donor address book for its
        // consumers; the project pulls only what a config file lists.
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['sources' => [['from' => 'github', 'package' => 'acme/x']]],
        ]);

        Assert::same($cfg->sources, []);
    }

    public function inlineRemoteIsNotFetchedBeforeMigration(): void
    {
        // The legacy inline pull list takes effect only once a write-mode
        // run has moved it into skills.json.
        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => [
                'sources' => [['from' => 'github', 'package' => 'acme/x']],
                'remote' => [['from' => 'github', 'package' => 'acme/y']],
            ]],
        );

        Assert::same($resolution->config->sources, []);
        Assert::true($resolution->usedDeprecatedSourcesKey);
        Assert::true($resolution->deprecatedSourcesKeyInline);
    }

    public function bothSourcesAndRemoteInSkillsJsonThrows(): void
    {
        $this->writeSkillsJson([
            'sources' => [['from' => 'github', 'package' => 'acme/x']],
            'remote' => [['from' => 'github', 'package' => 'acme/y']],
        ]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json: both "sources" and "remote" are present; keep "sources" only');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function sourcesErrorMessagesUseSourcesKey(): void
    {
        // A bad entry parsed from `sources` reports the `sources` path.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json: sources[0]');

        $this->viaSkillsJson([
            'skills' => [
                'sources' => [['from' => 'mystery', 'package' => 'acme/x']],
            ],
        ]);
    }

    public function remoteErrorMessagesKeepRemoteKey(): void
    {
        // A bad entry parsed from the legacy `remote` key keeps saying
        // `remote` so the user sees the key they actually wrote.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.remote[0]');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'remote' => [['from' => 'mystery', 'package' => 'acme/x']],
            ],
        ]);
    }

    // ── deprecation flag on ProjectConfigResolution ─────────────────────

    public function forProjectInlineSourcesDoesNotFlagDeprecation(): void
    {
        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['sources' => [['from' => 'github', 'package' => 'acme/x']]]],
        );

        Assert::same($resolution->usedDeprecatedSourcesKey, false);
    }

    public function forProjectInlineRemoteFlagsDeprecation(): void
    {
        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['remote' => [['from' => 'github', 'package' => 'acme/x']]]],
        );

        Assert::same($resolution->usedDeprecatedSourcesKey, true);
    }

    public function forProjectExternalSourcesDoesNotFlagDeprecation(): void
    {
        $this->writeSkillsJson([
            'sources' => [['from' => 'github', 'package' => 'acme/x']],
        ]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->usedDeprecatedSourcesKey, false);
    }

    public function forProjectExternalRemoteFlagsDeprecation(): void
    {
        $this->writeSkillsJson([
            'remote' => [['from' => 'github', 'package' => 'acme/x']],
        ]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->usedDeprecatedSourcesKey, true);
        Assert::false($resolution->deprecatedSourcesKeyInline);
    }

    public function forProjectShadowedInlineKeysIncludeRemoteButNotSources(): void
    {
        // The legacy `remote` pull list is a project key a shadowed inline
        // block reports; `sources` is the donor address book, never shadowed.
        $this->writeSkillsJson(['target' => 'external/skills']);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => [
                'sources' => [['from' => 'github', 'package' => 'acme/x']],
                'remote' => [['from' => 'github', 'package' => 'acme/y']],
            ]],
        );

        Assert::same($resolution->ignoredInlineKeys, ['remote']);
    }

    // ── dir (path-only) adapter ─────────────────────────────────────────

    public function dirAdapterParses(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'sources' => [
                    ['from' => 'dir', 'path' => './skills'],
                ],
            ],
        ]);

        Assert::count($cfg->sources, 1);
        $entry = $cfg->sources[0];
        Assert::same($entry->from, 'dir');
        Assert::same($entry->path, './skills');
        Assert::same($entry->package, null);
        Assert::same($entry->url, null);
        Assert::same($entry->identifier(), './skills');
    }

    public function dirPathIsRequired(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('path is required for adapter "dir"');

        $this->viaSkillsJson([
            'skills' => [
                'sources' => [['from' => 'dir']],
            ],
        ]);
    }

    public function dirRejectsUrl(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('url is not allowed for adapter "dir" (use path)');

        $this->viaSkillsJson([
            'skills' => [
                'sources' => [['from' => 'dir', 'path' => './skills', 'url' => 'https://example.com/x.zip']],
            ],
        ]);
    }

    public function dirRejectsHost(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('host is not allowed for adapter "dir"');

        $this->viaSkillsJson([
            'skills' => [
                'sources' => [['from' => 'dir', 'path' => './skills', 'host' => 'https://example.com']],
            ],
        ]);
    }

    public function dirRejectsRef(): void
    {
        // A local directory has no version concept, so `ref` is
        // forbidden rather than silently ignored.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('ref is not allowed for adapter "dir"');

        $this->viaSkillsJson([
            'skills' => [
                'sources' => [['from' => 'dir', 'path' => './skills', 'ref' => 'v1.0.0']],
            ],
        ]);
    }

    public function dirAcceptsPackageOverride(): void
    {
        // Unlike name-based adapters, `package` on a dir entry is an
        // optional donor-name override and is not the identifier.
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'sources' => [
                    ['from' => 'dir', 'path' => '../shared-skills', 'package' => 'myorg/shared'],
                ],
            ],
        ]);

        $entry = $cfg->sources[0];
        Assert::same($entry->package, 'myorg/shared');
        Assert::same($entry->path, '../shared-skills');
        Assert::same($entry->identifier(), '../shared-skills');
    }

    public function dirAllowlistIsParsed(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'sources' => [
                    ['from' => 'dir', 'path' => './skills', 'skills' => ['deploy']],
                ],
            ],
        ]);

        Assert::same($cfg->sources[0]->skills, ['deploy']);
    }

    public function dirCompositeKeyUsesPath(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'sources' => [['from' => 'dir', 'path' => './skills']],
            ],
        ]);

        Assert::same($cfg->sources[0]->compositeKey(), 'dir||./skills');
    }

    public function dirDuplicatePathThrows(): void
    {
        // Two entries with the same `path` share a composite key
        // (`dir||./skills`) and are fatal, exactly like duplicate
        // name-based entries.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('duplicates an earlier entry');

        $this->viaSkillsJson([
            'skills' => [
                'sources' => [
                    ['from' => 'dir', 'path' => './skills'],
                    ['from' => 'dir', 'path' => './skills', 'package' => 'myorg/shared'],
                ],
            ],
        ]);
    }

    public function dirDifferentPathsCoexist(): void
    {
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'sources' => [
                    ['from' => 'dir', 'path' => './skills'],
                    ['from' => 'dir', 'path' => '../shared-skills'],
                ],
            ],
        ]);

        Assert::count($cfg->sources, 2);
    }

    public function dirPathKeyIsNotSweptIntoExtras(): void
    {
        // collectExtras must skip `path` — otherwise the identifier
        // would be duplicated into SourceEntry::extras.
        $cfg = $this->viaSkillsJson([
            'skills' => [
                'sources' => [
                    ['from' => 'dir', 'path' => './skills', 'custom' => 'x'],
                ],
            ],
        ]);

        Assert::same($cfg->sources[0]->path, './skills');
        Assert::same($cfg->sources[0]->extras, ['custom' => 'x']);
    }

    public function pathIsForbiddenOnNameBasedAdapter(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('path is not allowed for adapter "github" (dir only)');

        $this->viaSkillsJson([
            'skills' => [
                'sources' => [['from' => 'github', 'package' => 'acme/x', 'path' => './skills']],
            ],
        ]);
    }

    public function pathIsForbiddenOnUrlOnlyAdapter(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('path is not allowed for adapter "zip" (dir only)');

        $this->viaSkillsJson([
            'skills' => [
                'sources' => [['from' => 'zip', 'url' => 'https://example.com/x.zip', 'path' => './skills']],
            ],
        ]);
    }

    // ── dependencies: per-manager config & scoped trust ─────────────────

    public function dependenciesBoolShortFormTogglesManagers(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => true, 'npm' => false]],
        ]);

        Assert::same($cfg->managerEnabled, ['composer' => true, 'npm' => false]);
        Assert::true($cfg->isManagerEnabled('composer'));
        Assert::false($cfg->isManagerEnabled('npm'));
        Assert::same($cfg->trusted->patterns, []);
        Assert::same($cfg->trustedReplace, false);
    }

    public function dependenciesBoolFormEqualsEnabledObject(): void
    {
        // `true` ≡ `{ enabled: true }`, `false` ≡ `{ enabled: false }`.
        $boolForm = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['npm' => true]],
        ]);
        $objectForm = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['npm' => ['enabled' => true]]],
        ]);

        Assert::same($boolForm->managerEnabled, $objectForm->managerEnabled);
        Assert::same($boolForm->dependencies['npm']->enabled, true);
        Assert::same($objectForm->dependencies['npm']->enabled, true);
    }

    public function dependenciesComposerTrustedIsFoldedIntoFlatTrusted(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'dependencies' => [
                    'composer' => ['trusted' => ['acme/*', 'foo/bar'], 'trusted-replace' => true],
                ],
            ],
        ]);

        Assert::same($cfg->trustedReplace, true);
        Assert::same(\count($cfg->trusted->patterns), 2);
        Assert::true($cfg->trusted->trusts('acme/anything'));
        Assert::true($cfg->trusted->trusts('foo/bar'));
        Assert::false($cfg->trusted->trusts('foo/baz'));
    }

    public function dependenciesTrustedDoesNotImplicitlyEnableManager(): void
    {
        // Configuring `trusted` is separate from opting the walk in — an
        // npm object without `enabled` stays disabled by its per-manager
        // default.
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['npm' => ['trusted' => ['@myorg/*']]]],
        ]);

        Assert::false($cfg->isManagerEnabled('npm'));
        Assert::same($cfg->dependencies['npm']->enabled, null);
        Assert::same($cfg->dependencies['npm']->trusted, ['@myorg/*']);
    }

    public function dependenciesComposerObjectWithoutEnabledKeepsDefaultOn(): void
    {
        // composer's per-manager default is enabled, so a composer object
        // without `enabled` still resolves to on.
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => ['trusted' => ['acme/*']]]],
        ]);

        Assert::true($cfg->isManagerEnabled('composer'));
        Assert::same($cfg->dependencies['composer']->enabled, null);
    }

    public function dependenciesTrustedReplaceDefaultsFalse(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => ['trusted' => ['acme/*']]]],
        ]);

        Assert::same($cfg->trustedReplace, false);
        Assert::same($cfg->dependencies['composer']->trustedReplace, false);
    }

    public function dependenciesNpmAcceptsRegistryNamesVendorPatternRejects(): void
    {
        // npm patterns validate structurally only and are stored raw —
        // bare and scoped names that VendorPattern would reject pass.
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'dependencies' => ['npm' => ['trusted' => ['lodash', '@scope/pkg', '@scope/*']]],
            ],
        ]);

        Assert::same($cfg->dependencies['npm']->trusted, ['lodash', '@scope/pkg', '@scope/*']);
    }

    public function dependenciesGoAcceptsModulePaths(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'dependencies' => ['go' => ['trusted' => ['github.com/owner/mod', 'github.com/owner/*']]],
            ],
        ]);

        Assert::same($cfg->dependencies['go']->trusted, ['github.com/owner/mod', 'github.com/owner/*']);
    }

    public function dependenciesComposerBadPatternThrows(): void
    {
        // composer entries go through the VendorPattern grammar exactly
        // like the flat `trusted` list.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.dependencies.composer.trusted[0]');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => ['trusted' => ['bare-name']]]],
        ]);
    }

    public function dependenciesNpmNonStringEntryThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills.dependencies.npm.trusted[0] must be a non-empty string');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['npm' => ['trusted' => [42]]]],
        ]);
    }

    public function dependenciesDuplicateTrustedEntryThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('duplicates an earlier entry');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['npm' => ['trusted' => ['lodash', 'lodash']]]],
        ]);
    }

    public function dependenciesTrustedNotAListThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('dependencies.composer.trusted must be a list of patterns');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => ['trusted' => ['acme' => '*']]]],
        ]);
    }

    public function dependenciesUnknownManagerIdThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('not a known package manager');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['pip' => true]],
        ]);
    }

    public function dependenciesUnknownObjectFieldThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('unknown field "enabledd"');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => ['enabledd' => true]]],
        ]);
    }

    public function dependenciesEnabledNonBoolThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('dependencies.composer.enabled must be a boolean');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => ['enabled' => 'yes']]],
        ]);
    }

    public function dependenciesTrustedReplaceNonBoolThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('dependencies.composer.trusted-replace must be a boolean');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => ['trusted-replace' => 'yes']]],
        ]);
    }

    public function dependenciesAsListThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('must be a map of package-manager id');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer']],
        ]);
    }

    public function dependencyEntryAsListThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('dependencies.composer must be a boolean or an object');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => ['acme/*']]],
        ]);
    }

    public function dependenciesStructureIsExposedOnProjectConfig(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'dependencies' => [
                    'composer' => ['enabled' => false, 'trusted' => ['acme/*']],
                    'go' => ['trusted' => ['github.com/x/*'], 'trusted-replace' => true],
                ],
            ],
        ]);

        Assert::same(\array_keys($cfg->dependencies), ['composer', 'go']);
        Assert::same($cfg->dependencies['composer']->enabled, false);
        Assert::same($cfg->dependencies['composer']->trusted, ['acme/*']);
        Assert::same($cfg->dependencies['go']->enabled, null);
        Assert::same($cfg->dependencies['go']->trustedReplace, true);
        // composer entry drives the flat fields even when disabled.
        Assert::same($cfg->managerEnabled['composer'], false);
        Assert::true($cfg->trusted->trusts('acme/x'));
    }

    // ── dependencies: folding equivalence with the flat legacy form ─────

    public function dependenciesFoldingMatchesFlatForm(): void
    {
        // The new block and the equivalent flat trio must produce
        // identical `trusted` / `trustedReplace` / `managerEnabled` fields.
        $flat = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'trusted' => ['acme/*', 'foo/bar'],
                'trusted-replace' => true,
                'local' => ['composer' => true, 'npm' => false],
            ],
        ]);
        $new = (new ProjectConfigMapper())->fromExtra([
            'skills' => [
                'dependencies' => [
                    'composer' => ['enabled' => true, 'trusted' => ['acme/*', 'foo/bar'], 'trusted-replace' => true],
                    'npm' => false,
                ],
            ],
        ]);

        Assert::same($flat->trustedReplace, $new->trustedReplace);
        Assert::same($flat->managerEnabled, $new->managerEnabled);
        Assert::same(
            \array_map(static fn(\LLM\Skills\Config\VendorPattern $p): string => $p->raw, $flat->trusted->patterns),
            \array_map(static fn(\LLM\Skills\Config\VendorPattern $p): string => $p->raw, $new->trusted->patterns),
        );
    }

    public function legacyFlatFormLeavesDependenciesStructureEmpty(): void
    {
        $cfg = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['trusted' => ['acme/*']],
        ]);

        Assert::same($cfg->dependencies, []);
        Assert::true($cfg->trusted->trusts('acme/x'));
    }

    // ── dependencies: mixing with legacy keys is fatal ──────────────────

    public function dependenciesWithLegacyTrustedInlineThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills: both "dependencies" and legacy "trusted" are present; keep "dependencies" only');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => true], 'trusted' => ['acme/*']],
        ]);
    }

    public function dependenciesWithLegacyTrustedReplaceInlineThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills: both "dependencies" and legacy "trusted-replace" are present; keep "dependencies" only');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => true], 'trusted-replace' => true],
        ]);
    }

    public function dependenciesWithLegacyLocalInlineThrows(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('extra.skills: both "dependencies" and legacy "local" are present; keep "dependencies" only');

        (new ProjectConfigMapper())->fromExtra([
            'skills' => ['dependencies' => ['composer' => true], 'local' => ['npm' => true]],
        ]);
    }

    public function dependenciesWithLegacyTrustedInSkillsJsonThrows(): void
    {
        $this->writeSkillsJson(['dependencies' => ['composer' => true], 'trusted' => ['acme/*']]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json: both "dependencies" and legacy "trusted" are present; keep "dependencies" only');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function dependenciesWithLegacyTrustedReplaceInSkillsJsonThrows(): void
    {
        $this->writeSkillsJson(['dependencies' => ['composer' => true], 'trusted-replace' => true]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json: both "dependencies" and legacy "trusted-replace" are present; keep "dependencies" only');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function dependenciesWithLegacyLocalInSkillsJsonThrows(): void
    {
        $this->writeSkillsJson(['dependencies' => ['composer' => true], 'local' => ['npm' => true]]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json: both "dependencies" and legacy "local" are present; keep "dependencies" only');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    // ── dependencies: deprecation flag lists the legacy keys used ───────

    public function forProjectInlineDependenciesDoesNotFlagDeprecation(): void
    {
        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['dependencies' => ['composer' => true]]],
        );

        Assert::same($resolution->usedDeprecatedDependencyKeys, []);
    }

    public function forProjectInlineLegacyTrustedFlagsDeprecation(): void
    {
        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['trusted' => ['acme/*']]],
        );

        Assert::same($resolution->usedDeprecatedDependencyKeys, ['trusted']);
    }

    public function forProjectListsEveryLegacyDependencyKeyFound(): void
    {
        // The flag names exactly the legacy keys the winning block used,
        // in canonical order.
        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => [
                'trusted' => ['acme/*'],
                'trusted-replace' => true,
                'local' => ['composer' => true],
            ]],
        );

        Assert::same($resolution->usedDeprecatedDependencyKeys, ['trusted', 'trusted-replace', 'local']);
    }

    public function forProjectExternalLegacyDependencyKeysFlagDeprecation(): void
    {
        $this->writeSkillsJson(['local' => ['composer' => true], 'trusted' => ['acme/*']]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->usedDeprecatedDependencyKeys, ['trusted', 'local']);
    }

    public function forProjectExternalDependenciesDoesNotFlagDeprecation(): void
    {
        $this->writeSkillsJson(['dependencies' => ['composer' => ['trusted' => ['acme/*']]]]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->usedDeprecatedDependencyKeys, []);
    }

    // ── vendor-sources toggle ──

    public function vendorSourcesDefaultsToTrue(): void
    {
        $config = (new ProjectConfigMapper())->fromExtra(['skills' => []]);

        Assert::true($config->vendorSources);
    }

    public function vendorSourcesFalseIsMapped(): void
    {
        $config = (new ProjectConfigMapper())->fromExtra([
            'skills' => ['vendor-sources' => false],
        ]);

        Assert::false($config->vendorSources);
    }

    public function vendorSourcesRejectsNonBoolean(): void
    {
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('vendor-sources must be a boolean');

        (new ProjectConfigMapper())->fromExtra(['skills' => ['vendor-sources' => 'yes']]);
    }

    public function vendorSourcesIsReportedAsShadowedInlineKey(): void
    {
        $this->writeSkillsJson(['target' => '.agents/skills']);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['vendor-sources' => false]],
        );

        Assert::true(\in_array('vendor-sources', $resolution->ignoredInlineKeys, true));
    }

    // ── clean toggle ──

    public function cleanDefaultsToFalse(): void
    {
        $this->writeSkillsJson(['target' => '.agents/skills']);

        $config = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null)->config;

        Assert::false($config->clean);
    }

    public function cleanTrueInSkillsJsonIsMapped(): void
    {
        $this->writeSkillsJson(['clean' => true]);

        $config = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null)->config;

        Assert::true($config->clean);
    }

    public function cleanRejectsNonBoolean(): void
    {
        $this->writeSkillsJson(['clean' => 'yes']);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json: clean must be a boolean');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function cleanRejectsNull(): void
    {
        $this->writeSkillsJson(['clean' => null]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json: clean must be a boolean');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function inlineCleanIsIgnored(): void
    {
        // Inline `extra.skills` describes the package to its consumers, so a
        // consumer-side wipe switch has no business there.
        $config = (new ProjectConfigMapper())->fromExtra(['skills' => ['clean' => true]]);

        Assert::false($config->clean);
    }

    public function inlineCleanIsNotReportedAsShadowed(): void
    {
        $this->writeSkillsJson(['target' => '.agents/skills']);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['clean' => true]],
        );

        Assert::same($resolution->ignoredInlineKeys, []);
    }

    // ── audit block ──

    public function auditDefaultsToNull(): void
    {
        $this->writeSkillsJson(['target' => '.agents/skills']);

        $config = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null)->config;

        Assert::null($config->audit);
    }

    public function auditInSkillsJsonIsMapped(): void
    {
        $this->writeSkillsJson(['audit' => [
            'steps' => [['type' => 'rules'], ['type' => 'skills-sh', 'required' => true]],
            'fail-on' => 'warn',
            'exclude' => ['acme/*'],
        ]]);

        $audit = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null)->config->audit;

        Assert::notNull($audit);
        Assert::same(\array_map(static fn(StepConfig $s): string => $s->id, $audit->steps), ['rules', 'skills-sh']);
        Assert::true($audit->steps[1]->required);
        Assert::same($audit->failOn, VerdictStatus::Warn);
        Assert::equals($audit->exclude, [new ExcludeRule('acme/*')]);
    }

    public function auditErrorsNameTheFile(): void
    {
        $this->writeSkillsJson(['audit' => ['fail-on' => 'pass']]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.json')
            ->withMessageContaining('fail-on must be one of');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function inlineAuditIsIgnored(): void
    {
        $config = (new ProjectConfigMapper())->fromExtra(['skills' => ['audit' => ['steps' => [['type' => 'rules']]]]]);

        Assert::null($config->audit);
    }

    public function malformedInlineAuditIsIgnored(): void
    {
        $config = (new ProjectConfigMapper())->fromExtra(['skills' => ['audit' => 'nonsense']]);

        Assert::null($config->audit);
    }

    public function auditSurvivesTheWithers(): void
    {
        $this->writeSkillsJson(['audit' => ['fail-on' => 'unknown']]);
        $config = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null)->config;

        Assert::same($config->withTarget('other/skills')->audit, $config->audit);
        Assert::same($config->withAliases(['.claude/skills'])->audit, $config->audit);
        Assert::same($config->withOrigins([])->audit, $config->audit);
    }

    public function forProjectExtendsSharedAuditStepsFromTheLocalFile(): void
    {
        $this->writeSkillsJson(['audit' => [
            'steps' => [['type' => 'rules']],
            'exclude' => ['acme/*'],
            'cache' => 'shared-audit.json',
        ]]);
        $this->writeLocalJson(['audit' => [
            'steps' => ['...', ['type' => 'command', 'id' => 'mine', 'run' => ['my-audit']]],
            'exclude' => ['beta/*', '...'],
            'fail-on' => 'warn',
        ]]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
        $audit = $resolution->config->audit;

        Assert::notNull($audit);
        Assert::same(\array_map(static fn(StepConfig $s): string => $s->id, $audit->steps), ['rules', 'mine']);
        Assert::equals($audit->exclude, [new ExcludeRule('beta/*'), new ExcludeRule('acme/*')]);
        Assert::same($audit->cache, 'shared-audit.json');
        Assert::same($audit->failOn, VerdictStatus::Warn);
        Assert::same(
            $resolution->layers[0]->describe(),
            'skills.local.json: audit.steps +1, audit.exclude +1, audit.fail-on=warn',
        );
    }

    public function forProjectLetsTheLocalFileReplaceSharedAuditSteps(): void
    {
        $this->writeSkillsJson(['audit' => ['steps' => [['type' => 'rules']]]]);
        $this->writeLocalJson(['audit' => ['steps' => [['type' => 'skills-sh']]]]);

        $audit = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null)->config->audit;

        Assert::notNull($audit);
        Assert::same(\array_map(static fn(StepConfig $s): string => $s->id, $audit->steps), ['skills-sh']);
    }

    // ── ref flavours in sources[] ──

    public function sourcesRefSelfVersionIsRejectedInProjectConfig(): void
    {
        // `self.version` binds to the version of the declaring vendor
        // package; project config has no such package, so the alias is
        // caught at load time instead of 404-ing as a literal tag.
        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('"self.version" is only supported in a vendor package');

        $this->viaSkillsJson(['skills' => [
            'sources' => [['from' => 'github', 'package' => 'acme/skills', 'ref' => 'self.version']],
        ]]);
    }

    public function sourcesRefExactConstraintIsAccepted(): void
    {
        $config = $this->viaSkillsJson(['skills' => [
            'sources' => [['from' => 'github', 'package' => 'acme/skills', 'ref' => '=1.2.3']],
        ]]);

        Assert::count($config->sources, 1);
        Assert::same($config->sources[0]->ref, '=1.2.3');
    }

    // ── forProject(): skills.local.json layered over the base ───────────

    public function forProjectWithoutALocalFileReportsNoLayers(): void
    {
        $this->writeSkillsJson(['target' => 'external/skills']);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->layers, []);
    }

    public function forProjectLayersTheLocalFileOverSkillsJson(): void
    {
        $this->writeSkillsJson([
            'target' => '.agents/skills',
            'aliases' => ['.claude/skills'],
            'dependencies' => ['composer' => ['trusted' => ['acme/*']]],
        ]);
        $this->writeLocalJson([
            'aliases' => ['.cursor/skills'],
            'vendor-sources' => false,
            'dependencies' => ['composer' => ['trusted' => ['spiral/*']]],
        ]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->config->target, '.agents/skills');
        Assert::same($resolution->config->aliases, ['.claude/skills', '.cursor/skills']);
        Assert::false($resolution->config->vendorSources);
        Assert::true($resolution->config->trusted->trusts('acme/a'));
        Assert::true($resolution->config->trusted->trusts('spiral/b'));
        Assert::count($resolution->layers, 1);
        Assert::same(
            $resolution->layers[0]->describe(),
            'skills.local.json: aliases +1, vendor-sources=false, dependencies.composer.trusted +1',
        );
        Assert::same($resolution->layers[0]->addedAliases, ['.cursor/skills']);
        Assert::true($resolution->layers[0]->changed('aliases'));
        Assert::false($resolution->layers[0]->changed('target'));
    }

    public function forProjectOverridesPathFromRootLocally(): void
    {
        $this->writeSkillsJson(['path-from-root' => 'packages/api']);
        $this->writeLocalJson(['path-from-root' => 'api']);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->config->pathFromRoot, 'api');
    }

    public function forProjectTreatsALoneLocalFileAsTheMainFile(): void
    {
        $this->writeLocalJson(['target' => 'mine/skills', 'clean' => true]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->config->target, 'mine/skills');
        Assert::true($resolution->config->clean);
    }

    public function forProjectLetsTheLocalFileSetFileOnlyKeysOverAnInlineBase(): void
    {
        // `clean` under inline `extra.skills` is ignored; set locally, it applies.
        $this->writeLocalJson(['clean' => true]);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['target' => 'inline/skills']],
        );

        Assert::same($resolution->config->target, 'inline/skills');
        Assert::true($resolution->config->clean);
    }

    public function forProjectIgnoresAnInlineFileOnlyKeyUnderALocalFile(): void
    {
        $this->writeLocalJson(['aliases' => ['.claude/skills']]);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['clean' => true, 'source' => 'skills']],
        );

        Assert::false($resolution->config->clean);
    }

    public function forProjectMergesLocalTrustIntoALegacyInlineBase(): void
    {
        $this->writeLocalJson(['dependencies' => ['composer' => ['trusted' => ['spiral/*']]]]);

        $resolution = (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => [
                'trusted' => ['acme/skills-basic', 'acme/skills-basic'],
                'remote' => [['from' => 'dir', 'path' => './team']],
            ]],
        );

        Assert::true($resolution->config->trusted->trusts('acme/skills-basic'));
        Assert::true($resolution->config->trusted->trusts('spiral/demo'));
        // The inline `remote` pull list waits for migration; only the local
        // file's own entries would be fetched.
        Assert::same($resolution->config->sources, []);
        Assert::true($resolution->usedDeprecatedSourcesKey);
        Assert::same($resolution->usedDeprecatedDependencyKeys, ['trusted']);
    }

    public function forProjectDisablesASharedSourceWithAnEmptyLocalAllowlist(): void
    {
        $this->writeSkillsJson(['sources' => [['from' => 'dir', 'path' => './team']]]);
        $this->writeLocalJson(['sources' => [['from' => 'dir', 'path' => './team', 'skills' => []]]]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::count($resolution->config->sources, 1);
        Assert::same($resolution->config->sources[0]->skills, []);
    }

    public function forProjectPrefixesLocalFileErrorsWithItsName(): void
    {
        $this->writeLocalJson(['discovery' => 'yes']);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('skills.local.json: discovery must be a boolean');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectRejectsUnknownKeysInTheLocalFile(): void
    {
        $this->writeLocalJson(['tagret' => 'x']);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessageContaining('skills.local.json: unknown top-level key "tagret"');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectRejectsDeprecatedKeysInTheLocalFile(): void
    {
        $this->writeLocalJson(['local' => ['composer' => false]]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('skills.local.json: deprecated key "local" is not accepted here; use "dependencies"');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectChecksLocalAliasesAgainstTheSharedTarget(): void
    {
        // The default target is free for an alias once the shared file
        // moves the target elsewhere.
        $this->writeSkillsJson(['target' => '.claude/skills']);
        $this->writeLocalJson(['aliases' => ['.agents/skills']]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->config->aliases, ['.agents/skills']);
    }

    public function forProjectNamesBothFilesWhenALocalTargetHitsASharedAlias(): void
    {
        $this->writeSkillsJson(['aliases' => ['.claude/skills']]);
        $this->writeLocalJson(['target' => '.claude/skills']);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('skills.json: aliases[0] (.claude/skills) cannot equal skills.local.json: target');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectNamesBothFilesWhenALocalAliasHitsTheSharedTarget(): void
    {
        $this->writeSkillsJson(['target' => '.claude/skills']);
        $this->writeLocalJson(['aliases' => ['.cursor/skills', '.claude/skills/']]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('skills.local.json: aliases[1] (.claude/skills/) cannot equal skills.json: target');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectMatchesADotPrefixedLocalAliasAgainstTheSharedTarget(): void
    {
        $this->writeSkillsJson(['target' => '.claude/skills']);
        $this->writeLocalJson(['aliases' => ['./.claude/skills']]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('skills.local.json: aliases[0] (./.claude/skills) cannot equal skills.json: target');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectNamesTheInlineBlockWhenALocalTargetHitsAnInlineAlias(): void
    {
        $this->writeLocalJson(['target' => '.claude/skills']);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('extra.skills.aliases[0] (.claude/skills) cannot equal skills.local.json: target');

        (new ProjectConfigMapper())->forProject(
            Path::create($this->tmp),
            ['skills' => ['aliases' => ['.claude/skills']]],
        );
    }

    public function forProjectNamesTheDefaultTargetWhenNoLayerSetsOne(): void
    {
        $this->writeLocalJson(['aliases' => ['.agents/skills']]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('skills.local.json: aliases[0] (.agents/skills) cannot equal the default target');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectTreatsAnAliasSpelledDifferentlyAsTheSameAlias(): void
    {
        $this->writeSkillsJson(['aliases' => ['.claude/skills']]);
        $this->writeLocalJson(['aliases' => ['.claude/skills/', '.cursor\\skills']]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->config->aliases, ['.claude/skills', '.cursor\\skills']);
        Assert::same($resolution->layers[0]->summary, ['aliases +1']);
    }

    public function forProjectKeepsSharedDependenciesUnderAnEmptyLocalObject(): void
    {
        $this->writeSkillsJson(['dependencies' => ['composer' => ['trusted' => ['acme/*']]]]);
        \file_put_contents($this->tmp . '/skills.local.json', '{"dependencies": {}}');

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::true($resolution->config->trusted->trusts('acme/a'));
        Assert::same($resolution->layers[0]->summary, []);
    }

    public function forProjectRejectsANullThatWouldEraseASharedValue(): void
    {
        $this->writeSkillsJson(['target' => 'shared/skills']);
        $this->writeLocalJson(['target' => null]);

        Expect::exception(MalformedProjectConfig::class)
            ->withMessage('skills.local.json: target must not be null');

        (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);
    }

    public function forProjectRecordsTheFileTheTargetComesFrom(): void
    {
        $this->writeSkillsJson(['target' => 'shared/skills', 'aliases' => ['.claude/skills']]);
        $this->writeLocalJson(['aliases' => ['.cursor/skills']]);

        $shared = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        $this->writeLocalJson(['target' => 'mine/skills']);
        $local = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($shared->config->targetOrigin, 'skills.json');
        Assert::same($local->config->targetOrigin, 'skills.local.json');
    }

    public function forProjectRecordsTheFileEachAliasComesFrom(): void
    {
        $this->writeSkillsJson(['aliases' => ['.claude/skills', '.cursor/skills']]);
        $this->writeLocalJson(['aliases' => ['.cursor/skills', '.codex/skills']]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->config->aliasOrigins, [
            0 => 'skills.json',
            1 => 'skills.json',
            2 => 'skills.local.json',
        ]);
    }

    public function forProjectRecordsNoAliasFilesWithoutALocalFile(): void
    {
        $this->writeSkillsJson(['aliases' => ['.claude/skills']]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->config->aliasOrigins, []);
    }

    public function forProjectRecordsTheSourcesTheLocalFileDeclares(): void
    {
        $this->writeSkillsJson(['sources' => [['from' => 'dir', 'path' => './team']]]);
        $this->writeLocalJson(['sources' => [['from' => 'dir', 'path' => './mine']]]);

        $resolution = (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null);

        Assert::same($resolution->layers[0]->sourceIdentities, ['dir||./mine']);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeLocalJson(array $data): void
    {
        \file_put_contents(
            $this->tmp . '/skills.local.json',
            \json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Map `$extra['skills']` as the content of `skills.json`, the only
     * place a project's own `sources` pull list is read from.
     *
     * @param array{skills: array<string, mixed>} $extra
     */
    private function viaSkillsJson(array $extra): ProjectConfig
    {
        $this->writeSkillsJson($extra['skills']);

        return (new ProjectConfigMapper())->forProject(Path::create($this->tmp), null)->config;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeSkillsJson(array $data): void
    {
        \file_put_contents(
            $this->tmp . '/skills.json',
            \json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
        );
    }
}
