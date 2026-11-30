<p align="center">
    <picture>
        <source media="(prefers-color-scheme: dark)" srcset="https://github.com/roxblnfk/skills/blob/master/resources/logo-dark.svg?raw=true">
        <img alt="llm/skills"
             src="https://github.com/roxblnfk/skills/blob/master/resources/logo-light.svg?raw=true"
             style="width: 6in; display: block"
        />
    </picture>
</p>

<p align="center">Distribute AI Skills as Composer dependencies</p>

<div align="center">

[![Vibe Index](https://img.shields.io/static/v1?label=Vibe+Index&message=2.8&color=1db8a4&style=for-the-badge&logo=data%3Aimage%2Fsvg%2Bxml%3Bbase64%2CPHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNCAyNCIgZmlsbD0iI2ZmZiI%2BPHBhdGggZD0iTTkgNCBROSAxMyAxOCAxMyBROSAxMyA5IDIyIFE5IDEzIDAgMTMgUTkgMTMgOSA0IFoiLz48cGF0aCBkPSJNMTkgMSBRMTkgNiAyNCA2IFExOSA2IDE5IDExIFExOSA2IDE0IDYgUTE5IDYgMTkgMSBaIi8%2BPHBhdGggZD0iTTIwIDE0IFEyMCAxOCAyNCAxOCBRMjAgMTggMjAgMjIgUTIwIDE4IDE2IDE4IFEyMCAxOCAyMCAxNCBaIi8%2BPC9zdmc%2B)](https://github.com/roxblnfk/action-vibe-index)
[![Support on Boosty](https://img.shields.io/static/v1?style=for-the-badge&label=&message=Sponsorship&logo=Boosty&logoColor=white&color=%23F15F2C)](https://boosty.to/roxblnfk)

</div>

<br />

A **Composer plugin** that downloads AI Skills from your Composer/vendor packages **and** from
arbitrary Git repositories (GitHub and GitLab, added with `skills:add`), then keeps them synced into
a project-local directory (default `.agents/skills/`).

An *AI Skill* is a directory containing a `SKILL.md` plus any auxiliary files (templates,
examples, fixtures). The directory name is the skill's identity; coding-agent tools read
`SKILL.md` to learn project-specific instructions, conventions, and recipes.

Skills are assembled in the consumer project on demand, or automatically on `composer install` /
`update`. A package doesn't even have to declare anything: skills are
[auto-discovered](#auto-discovery) by their `SKILL.md` files wherever they live.


## Install

```bash
composer require --dev llm/skills
```

[![PHP](https://img.shields.io/packagist/php-v/llm/skills.svg?style=flat-square&logo=php)](https://packagist.org/packages/llm/skills)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/llm/skills.svg?style=flat-square&logo=packagist)](https://packagist.org/packages/llm/skills)
[![License](https://img.shields.io/packagist/l/llm/skills.svg?style=flat-square)](LICENSE.md)
[![Total Downloads](https://img.shields.io/packagist/dt/llm/skills.svg?style=flat-square)](https://packagist.org/packages/llm/skills/stats)

Composer will prompt to allow the plugin during install — answer **y**. (For non-interactive
setups, pre-allow with `"config": { "allow-plugins": { "llm/skills": true } }` in
`composer.json`.)

That is the whole setup. On the next `composer install` / `update`, a project with no
`skills.json` gets a proposed configuration built from the agent directories it already has
(`.claude/`, `.cursor/`, …) and a single question to confirm it. Press **Enter** and the file
is written and your skills are synced; answer **n** and nothing is written.

To do it yourself, or to revisit the choices later:

```bash
composer skills:init            # the full wizard: target, aliases, trust, auto-sync, clean
composer skills:init --quick    # take the detected layout, confirm once
composer skills:init --force    # re-run over an existing skills.json
```

Any config value can also be passed up front — `--target`, `--alias`, `--trust`,
`--auto-sync` / `--no-auto-sync`, `--discovery` / `--no-discovery`, `--clean` / `--no-clean`. In the wizard they arrive
pre-filled at the prompt; with `--quick` (or in CI) they are simply written, which makes the
whole setup one scriptable line:

```bash
composer skills:init --quick --target=.claude/skills --alias=.agents/skills --trust='acme/*'
```

Either way you end up with a `skills.json` you commit alongside `composer.json`, and the skills
synced right after it is written (`--no-sync` skips that). See
[Project configuration](#project-configuration) for the full reference. The plugin still works
without the file — defaults are sensible — but committing an explicit `skills.json` is what
makes your skill setup reproducible across the team.

Auto-sync after every `composer install` / `update` is **on by default**, so after `init` you
get fresh skills with no further setup. To opt out, set `"auto-sync": false` in `skills.json`.
Note that `--no-scripts` does **not** skip it: that flag only disables the `scripts` section of
`composer.json`, while auto-sync is a plugin event listener. To skip it for a single invocation,
use `--no-plugins`, which disables every Composer plugin for that run. In CI — wherever the `CI`
environment variable is set, as GitHub Actions, GitLab CI and most others do — auto-sync is
skipped, since skills serve development; run `composer skills:update` in a job that needs them.

### The bundled `llm-skills` skill

The package ships one skill of its own, `llm-skills`, synced like any other. Invoke it by
hand (`/llm-skills` in Claude Code) whenever you want an agent to help with skills: configure
`skills.json`, publish skills from a package, decide what to trust, audit a third-party skill,
find or write a new one. It runs deterministic checks for you:

```bash
composer skills:validate                                            # config, shipped skills, donor conflicts
composer skills:lint path/to/skill                                  # spec + plugin rules
php .agents/skills/llm-skills/scripts/check-project.php             # config and git hygiene
php .agents/skills/llm-skills/scripts/scan-skill.php path/to/skill  # security pre-screen
```

### Global composer installation

Install once and use the `skills:*` commands in any project:

```bash
composer global require llm/skills
```

Then from any project root:

```bash
composer skills:show
composer skills:update
```

Project-level settings (`target`, `dependencies`, `discovery`, …) live in the consumer project's
`skills.json` at the project root. See [Project configuration](#project-configuration) for the
full reference.

### Standalone binary

Every [release](https://github.com/roxblnfk/skills/releases) ships self-contained executables
that need no PHP installed: `skills-<version>-<os>-<arch>.tar.gz` for `linux` and `darwin`
(`amd64`, `arm64`) and `windows` (`amd64`). Unpack it and run the binary from the project root:

```bash
skills show
skills update
skills add owner/repo
```

The binary runs the same commands as the `bin/skills` script, without the `skills:` prefix.
In a project with `composer.json` it reads the installed packages from `vendor/` without loading
any Composer plugins.


## Commands

```
composer skills:init   [options]                  # alias: skills:i
composer skills:update [<package>...] [options]   # alias: skills:u
composer skills:show   [<package>...] [options]   # alias: skills:s
composer skills:add    <input> [options]          # alias: skills:a
composer skills:validate [--fetch] [--json]
composer skills:lint [<path>...] [--json]
composer skills:audit [<package>...] [--changed|--installed] [--no-cache]
```

`skills:update` copies skills into the target directory. `skills:show` is read-only — it lists
every donor, the per-skill sync status, and what is being skipped and why. `skills:init`
bootstraps a [`skills.json`](#project-configuration) at the project root, syncs once it is
written, and (when `composer.json` carries legacy inline project keys) migrates them out. The
plugin offers the same thing on its own — as a single confirmation — the first time it runs in
a project that has no configuration. `skills:add` registers
a donor that lives outside Composer (e.g. a GitHub repository) and immediately fetches its
skills — see [Donor sources](#donor-sources). `skills:validate` is the CI check of a project:
it validates the skills configuration, what `composer.json` declares for distribution and the
skills shipped from `extra.skills.source`, and checks the donors a sync would install from
— in `vendor/`, and with `--fetch` the remote sources too — without installing anything. It
exits `1` on any error, including two trusted donors shipping one skill name; problems inside
a donor's skills are warnings, since the project cannot fix them. `skills:lint` checks any skill
directories against the Agent Skills specification and the rules this plugin installs by,
printing one finding per line with its fix and exiting `1` on any error. `skills:audit` runs
the [audit gate](#audit-gate) over the skills a sync would install without installing them.

| Option                | Where  | Description                                                                                                                                                        |
|-----------------------|--------|--------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `<package>...`        | both   | Restrict to matching donors. Exact (`acme/foo`) or wildcard (`acme/*`, `*`). Listed packages are treated as **trusted** for this run (see [Trust](#trust)).        |
| `--target=PATH`, `-t` | both   | Override the configured target directory for this run.                                                                                                             |
| `--alias=PATH`        | update | Extra path mirrored at the target via a junction/symlink (repeatable). Passing `--alias` at all replaces the configured aliases entirely. See [Aliases](#aliases). |
| `--trust=PATTERN`     | both   | Trust an extra pattern for this run (repeatable).                                                                                                                  |
| `--discovery`         | both   | Include packages that ship `SKILL.md` files but do not declare `extra.skills` — on by default (see [Auto-discovery](#auto-discovery)).                              |
| `--no-discovery`      | both   | The opposite: consider only packages that declare `extra.skills`.                                                                                                  |
| `--quick`             | init   | Answer every question from the detected project layout; confirm once.                                                                                              |
| `--no-sync`           | init   | Write the config without syncing afterwards.                                                                                                                       |
| `--target=PATH`       | init   | Pre-fill the `target` answer. In the wizard it arrives at the prompt; with `--quick` it is written as-is.                                                          |
| `--alias=PATH`        | init   | Pre-fill `aliases` (repeatable). Passing it at all replaces the detected list.                                                                                     |
| `--trust=PATTERN`     | init   | Pre-fill `dependencies.composer.trusted` (repeatable).                                                                                                             |
| `--auto-sync`, `--no-auto-sync` | init | Pre-fill `auto-sync`. Unrelated to `--no-sync`, which only skips the one sync `init` itself runs.                                                        |
| `--discovery`, `--no-discovery` | init | Pre-fill `discovery`.                                                                                                                                    |
| `--clean`, `--no-clean` | init | Pre-fill `clean`, replacing the value proposed from what the target holds.                                                                   |
| `--from=ID`           | update | Scope the sync to a single provider id (`composer`, `github`, …). See [Donor sources](#donor-sources).                                                              |
| `--clean`             | update | Delete installed skills before copying, including ones no donor ships any more. See [Clean install](#clean-install).                                                |
| `--no-clean`          | update | Skip the clean for this run even when `skills.json` sets `"clean": true`. Wins over `--clean` when both are given.                                                |
| `--dry-run`           | update | Print actions; no files written.                                                                                                                                   |
| `--local`             | add    | Write the entry to the personal, git-ignored `skills.local.json` instead of `skills.json`. See [Personal overrides](#personal-overrides-skillslocaljson).             |

Short flag `-d` for `--discovery` is registered only by the standalone `bin/skills` binary;
inside Composer it is reserved for `--working-dir`.

### Examples

```bash
composer skills:update                                   # sync everything that is trusted
composer skills:update acme/skills-basic                  # sync one package (implicit trust)
composer skills:update 'acme/*'                           # sync an entire vendor namespace
composer skills:update --no-discovery                     # only packages that declare extra.skills
composer skills:update --alias=.claude/skills             # mirror target via a junction/symlink
composer skills:update --from=github                      # only refresh remote GitHub donors
composer skills:update --clean                            # wipe the target first, then reinstall
composer skills:update --dry-run                          # preview, write nothing
composer skills:show                                      # inspect: per-skill status, what is skipped
composer skills:init                                      # create skills.json (migrating inline keys), then sync
composer skills:init --quick                              # take the detected layout, confirm once
composer skills:init --quick --target=.claude/skills \
  --trust='acme/*' --no-auto-sync                         # scripted setup, no prompts
composer skills:add acme/skills                           # register a GitHub donor and sync it (github is the default)
composer skills:add acme/skills \
        --skill=code-review --skill=refactor              # narrow a donor to two skills
```

## Shipping skills (vendor side)

A donor package declares a directory whose immediate subdirectories are its skills:

```jsonc
// vendor/acme/skills-pro/composer.json
{
  "extra": {
    "skills": { "source": "resources/skills" }
  }
}
```

```
acme/skills-pro/
├── composer.json
└── resources/skills/
    ├── refactor/
    │   ├── SKILL.md
    │   └── templates/suggestion.md
    └── migrate/
        └── SKILL.md
```

After `skills:update`, the consumer project gets:

```
<project>/.agents/skills/
├── refactor/{SKILL.md, templates/suggestion.md}
└── migrate/SKILL.md
```

- `source` is relative to the package root.
- Each immediate subdirectory of `source` is one skill, copied recursively.
- Loose files at the root of `source` (e.g. `README.md`) are ignored.
- A package without `extra.skills` is still a donor if it ships `SKILL.md` files — see
  [Auto-discovery](#auto-discovery).

`source` also accepts a **list** of directories — useful for a monorepo published as a
single package whose skills live per component:

```jsonc
// vendor/acme/components/composer.json
{
  "extra": {
    "skills": { "source": ["packages/dto/skills", "packages/auth/skills"] }
  }
}
```

Every listed directory is scanned the same way as a single `source`; skills from all of
them are synced together.

### Internal skills

A skill meant for the package's own contributors (a release checklist, a repro procedure)
can sit beside the user-facing ones and still stay out of consumer projects. Mark it in its
`SKILL.md` frontmatter, the same way [skills.sh](https://skills.sh) does:

```yaml
---
name: release-checklist
description: Steps to cut a release of this package.
metadata:
  internal: true
---
```

`internal` accepts `true`, `"true"` and `"1"`. An internal skill is not installed from
Composer packages or remote donors. It is installed when:

- the donor's `skills` allowlist names it, whether in the project's `skills.json` (see
  [Per-entry skill allowlist](#per-entry-skill-allowlist)) or in a package's
  `extra.skills.sources`;
- it comes from a [`dir` source](#local-directory-donors-dir) in the project's own
  `skills.json`, which is how a package syncs its internal skills into its own repository.

`skills:show` lists the internal skills it skipped, so their absence is explainable. An
unscoped clean sync removes the copy of a skill that has become internal since it was installed.

### External sources (`extra.skills.sources`)

A package can also advertise skills that live **outside** the package itself — a separate
skills repository, or a bundle shared by several integration packages — using the same
`sources[]` vocabulary as `skills.json`.

The two lists share one syntax but answer different questions. `sources[]` in
**`skills.json`** is the consumer's pull list: *"my project takes skills from here"* —
you wrote it, so every entry is trusted by declaration. `sources[]` in a **package's
`composer.json`** is a donor's address book: *"my skills live over there"* — the same
statement `extra.skills.source` makes for in-package paths, just pointing outside. It is
third-party input, so it only takes effect when the declaring package clears the exact
same trust gate as its bundled skills would:

```jsonc
// vendor/acme/foo/composer.json
{
  "extra": {
    "skills": {
      "source": "resources/skills",                 // optional: in-package skills
      "sources": [                                   // external skills
        { "from": "github", "package": "acme/project-skills", "ref": "self.version" },
        { "from": "gitlab", "package": "acme/shared-skills", "skills": ["deploy"] }
      ]
    }
  }
}
```

- **Trust follows the declaring package.** The external bundle is fetched and synced exactly
  when `acme/foo` itself would be allowed to donate skills (built-in/project trust list,
  direct dependency, or a positional `skills:update acme/foo`). Unlike the project's own
  `sources[]`, a vendor-declared entry is never implicitly trusted. Projects can turn the
  feature off entirely with `"vendor-sources": false` in `skills.json`.
- **`ref: "self.version"`** pins the external source to the installed version of the
  declaring package — made for monorepos that tag the skills repository in lockstep. A
  released version resolves to the matching tag (`1.4.2` finds `v1.4.2` or `1.4.2`); a
  branch install maps to the branch (`dev-main` → `main`, `1.x-dev` → `1.x`). A plain
  exact pin is also available as `"ref": "=1.4.2"` (works in `skills.json` too).
- **Shared bundles dedupe.** Several packages pointing at the same source and ref produce a
  single fetch and a single donor; their `skills` allowlists are merged (an entry without
  an allowlist means "all skills" and wins the merge), and the donor is approved when
  **any** of the declaring packages is trusted (or named positionally).
- **Your own project's address book is not your pull list.** `extra.skills.sources` in the
  root `composer.json` describes your package to *its* consumers. A project's pull list is
  `sources[]` in `skills.json` and `skills.local.json` only; the project never downloads from
  its own `extra.skills.sources`, and the migration of inline settings into `skills.json`
  leaves it in `composer.json`.
- **No chaining.** The fetched archive's own `extra.skills.sources` is ignored — depth is
  exactly one. Its `extra.skills.source` (path inside the archive) works as usual.
- The `dir` adapter is not allowed here — for in-package paths use `extra.skills.source`.
- Failures (unknown adapter, unresolvable ref, fetch error) are reported per entry as
  `acme/foo → github:acme/project-skills — <reason>` and never block the rest of the sync.


## Project configuration

Project-level settings live in a dedicated **`skills.json`** at the project root. The file
is the single source of truth for every decision the plugin makes in your project — what to
copy, where to put it, who to trust, whether to auto-sync. Skill *content* may arrive from
manifests you did not write (vendor packages, their
[external sources](#external-sources-extraskillssources)), but whether it is allowed in is
always governed here, by the trust lists and the `vendor-sources` toggle.

```jsonc
// <project-root>/skills.json
{
  "$schema": "https://raw.githubusercontent.com/roxblnfk/skills/master/resources/skills.schema.json",
  "target": ".agents/skills",
  "aliases": [".claude/skills", ".cursor/skills"],
  "discovery": true,
  "auto-sync": true,
  "path-from-root": "packages/api",

  "dependencies": {
    "composer": { "trusted": ["acme/*", "myorg/skills-internal"] }
  },
  "sources": [
    { "from": "github", "package": "acme/skills", "ref": "^1.2.0" },
    { "from": "github", "package": "team/skills-pack", "ref": "^2",
      "skills": ["code-review", "refactor"] }
  ]
}
```

| Key               | Type        | Default          | Description                                                                             |
|-------------------|-------------|------------------|-----------------------------------------------------------------------------------------|
| `target`          | string      | `.agents/skills` | Destination directory, relative to the project root.                                    |
| `aliases`         | string[]    | `[]`             | Mirror paths (junction/symlink) pointing at `target`. See [Aliases](#aliases).          |
| `discovery`       | bool        | `true`           | Consider packages that ship skills without declaring `extra.skills`. Set to `false` to sync only what is declared (CLI overrides either way). |
| `auto-sync`       | bool        | `true`           | Run `skills:update` after `composer install` / `update`. Set to `false` to opt out.     |
| `clean`           | bool        | `false`          | Make every sync a clean install: auto-sync, the sync after `skills:init` / `skills:add`, and `skills:update` without `--clean` / `--no-clean`. Never asks first. `skills.json` only. See [Clean by default](#clean-by-default). |
| `path-from-root`  | string      | _(unset)_        | The project's own location below an intended outer root, e.g. `packages/api`. When set, `target` and aliases resolve against (and stay inside) that verified root instead of the project directory. See [path-from-root](#path-from-root). |
| `dependencies`    | object      | `{}`             | Per-package-manager config: `<id>` → `bool` (walk toggle) or `{ enabled, trusted, trusted-replace }`. Ids: `composer` (walk default `true`), `npm`/`go` (future, default `false`). `trusted` extends the manager's trust list; `trusted-replace` makes it fully replace the built-in and direct-dependency trust. Deprecated aliases `trusted`, `trusted-replace`, `local` fold into this block. See [Trust](#trust) and [Donor sources](#donor-sources). |
| `vendor-sources`  | bool        | `true`           | Allow installed packages to advertise external sources via their own `extra.skills.sources` (gated by the same trust rules as the declaring package). Set to `false` to ignore them entirely. See [External sources](#external-sources-extraskillssources). |
| `sources`         | object[]    | `[]`             | The project's own donor source entries — implicitly trusted, you wrote them. Managed by `skills:add`; documented in [Donor sources](#donor-sources). Not to be confused with the trust-gated [`extra.skills.sources`](#external-sources-extraskillssources) a vendor package declares for itself. |

`.agents/skills/` is tool-agnostic so Claude Code, Cursor, Aider, … can read the same
directory. Redirect to `.claude/skills`, `.cursor/skills`, etc. for single-agent projects.

The fastest way to get a valid `skills.json` is `composer skills:init` (see below). Bootstrap
it once and commit it alongside `composer.json`.

> [!NOTE]
> **`remote` was renamed to `sources`.** Existing files keep working — `remote` is still read
> as a deprecated alias. Any write-mode command (`skills:update`, `skills:init`, `skills:add`)
> migrates the key in place and prints a `[migrate]` line; read-only `skills:show` just emits a
> `[deprecated]` notice. Having both `remote` and `sources` in the same file is a fatal config
> error — keep `sources` only.

> [!NOTE]
> **`trusted`, `trusted-replace` and `local` moved into `dependencies`.** Trust is now
> scoped per package manager, so the flat trust surface and the `local` toggle map collapse
> into one block: `dependencies.<id>` takes a bool (the old `local` toggle) or an object with
> `enabled` / `trusted` / `trusted-replace`. The three legacy keys keep working as deprecated
> aliases — flat `trusted`/`trusted-replace` fold into `dependencies.composer`. Write-mode
> commands migrate the file in place with a `[migrate]` line; `skills:show` just emits a
> `[deprecated]` notice. Having `dependencies` alongside any legacy key in the same file is a
> fatal config error — keep `dependencies` only.

### Strict shape

`skills.json` is **strict**:

- Unknown top-level keys fail the run.
- `$schema` is the only metadata key accepted (and silently stripped from the parsed config).
- A nested `config-file` key is rejected — the file is the config, not a pointer to one.

The PHP mapper is the authoritative validator at runtime; the
[`resources/skills.schema.json`](resources/skills.schema.json) document mirrors it for IDE /
editor support. A malformed `skills.json` is **fatal**; a malformed `extra.skills` block in a
*donor* package is skipped with a `-v` warning so one bad vendor never blocks the rest.

### Personal overrides (`skills.local.json`)

`skills.json` is committed and shared by the team. To adjust settings for yourself alone — add a
personal donor, mirror skills into the agent directory you use, change trust, or place skills
differently in a monorepo — put a **`skills.local.json`** next to it and keep it out of Git
(add it to `.gitignore`).

```jsonc
// <project-root>/skills.local.json — git-ignored
{
  "$schema": "https://raw.githubusercontent.com/roxblnfk/skills/master/resources/skills.schema.json",
  "aliases": [".cursor/skills"],
  "sources": [
    { "from": "dir", "path": "../my-skills" },
    { "from": "github", "package": "team/skills-pack", "skills": [] }
  ],
  "dependencies": { "composer": { "trusted": ["myorg/*"] } }
}
```

The file has the same strict shape and schema as `skills.json`; its errors are prefixed
`skills.local.json:`. The deprecated keys `remote`, `trusted`, `trusted-replace` and `local` are
rejected here, and so is `null` for any key, since it would erase a shared value. It is layered
over the shared configuration — `skills.json`, or the inline `extra.skills` block when there is
no `skills.json`, or the defaults when there is neither; on its own it acts as the main file. Keys merge as follows:

| Key | Rule |
|---|---|
| `target`, `path-from-root`, `discovery`, `auto-sync`, `clean`, `vendor-sources` | The local value wins. |
| `aliases` | Union: shared entries first, then local ones not already listed (compared as paths, so `./.claude/skills/` matches `.claude/skills`). |
| `sources` | Union keyed by source identity (`from`, `host`, `path` / `package` / `url`). A local entry with the identity of a shared one replaces it, so `"skills": []` disables a shared donor for you. |
| `dependencies.<id>.enabled`, `dependencies.<id>.trusted-replace` | The local value wins. A local `dependencies.<id>` given as a bool sets `enabled` only. |
| `dependencies.<id>.trusted` | Union. |

Local settings can add to `aliases` and trust lists but not remove from them. Every sync, and
`skills:show`, prints one line naming what the local file changed (`+N` added, `~N` replaced):

```
[local] skills.local.json: aliases +1, sources +1 ~1, dependencies.composer.trusted +1
```

`skills:show` also marks a target or alias the local file contributed with `[local]`, and labels a
donor from a local `sources` entry `[declared in skills.local.json]`.

Nothing writes merged values back: `skills:init`, `skills:add` and the config migrations touch
`skills.json` only, and never copy local settings into it. `skills:add --local` writes the new
entry to `skills.local.json` instead.

### `skills:init` — bootstrap and migrate

```bash
composer skills:init                  # migrate eagerly (same effect as a future skills:update)
composer skills:init --force          # overwrite an existing skills.json
composer skills:init --path=PATH      # non-default location (won't be auto-discovered)
```

`skills:init` is the explicit version of the migration that `skills:update` runs implicitly.
It exists for two cases:

- Pre-`skills:update` setup — bootstrap `skills.json` before the first sync.
- Standalone projects (no `composer.json` at cwd) — write a stub `skills.json` with the
  `$schema` pointer so editors can pick up the schema; nothing else is touched.

Refusal semantics:

- Refuses to overwrite an existing `skills.json` without `--force`.
- Refuses if the inline `extra.skills` block is malformed — fix `composer.json` first, then
  rerun.
- Refuses if `--path` points at an existing non-file (a directory etc.) with a clear error.

`--path=PATH` honours the project-root containment rule. Subsequent commands only
auto-discover `skills.json` at the project root, so a non-default `--path` also emits a
notice telling the user to move the file.

> [!NOTE]
> **Upgrading from inline `extra.skills`?** Early versions of `llm/skills` kept project
> settings under `extra.skills` in `composer.json`. That surface is deprecated. Starting with
> **1.3.0**, the first write-mode run (`skills:update`, `skills:init`, or the
> `post-update-cmd` auto-sync hook) moves the project keys into `skills.json` automatically
> and prints a `[migrate]` line. `skills:show` and `post-install-cmd` stay read-only and just
> emit a one-line notice. Donor-side `extra.skills.source` and `extra.skills.sources` are never
> touched. The legacy inline `remote` pull list is validated but never fetched; the first
> write-mode run moves it into `sources` in `skills.json`.


## Aliases

A single project often needs the same skills directory available to several coding agents at
once — Claude Code at `.claude/skills`, Cursor at `.cursor/skills`, plus an agent-agnostic
`.agents/skills`. Copying the same bytes into N places wastes disk and forces them out of sync.

`aliases` keeps **one** real directory (`target`) and creates additional paths as
OS-level mirrors:

- **POSIX** — symbolic links via `symlink(2)` with a relative target
  (`.claude/skills -> ../.agents/skills`), so an alias keeps working when the project is
  moved or mounted at another path, e.g. synced inside a container and used on the host.
- **Windows** — directory **junctions** via `mklink /J`. Junctions work without
  admin/dev-mode privilege, unlike `SeCreateSymbolicLink`. Cross-volume junctions are
  refused with a non-zero exit; the plugin never silently degrades to a copy.

```jsonc
// <project-root>/skills.json
{
  "target":  ".agents/skills",
  "aliases": [".claude/skills", ".cursor/skills"]
}
```

`skills:update` produces one real `.agents/skills/` plus two link paths pointing at it. Reads
through any path see the same files.

### Behaviour

- **Idempotent.** A second run sees the existing link and treats it as already-correct.
- **Non-destructive.** If the alias path already exists as a real directory, the run fails
  with a non-zero exit and leaves the directory untouched. To convert it, remove the
  directory manually and re-run — the plugin never destroys user content.
- **Stray links are re-pointed.** A symlink or junction at the alias path that leads
  anywhere but the target — into a copy of the project, a path from another mount point, or
  nowhere at all — is replaced; the directory it led to is left as it was. On POSIX an
  absolute symlink to the target is rewritten in the relative form too. The output names
  the old value: `[link] … (replaced link to …)`, and `skills:show` flags such an alias as
  `[relink: was → …]`.
- **Stale aliases not pruned.** Removing an entry from `aliases` does not delete the
  junction/symlink on disk. Clean it up manually if needed.
- **CLI override is total.** `--alias=PATH` (repeatable) replaces the configured `aliases`
  for that run — there is no merging.

```bash
composer skills:update --alias=.claude/skills --alias=.cursor/skills
```

### Git

Alias paths are build artefacts and typically belong in `.gitignore`:

```gitignore
.claude/skills
.cursor/skills
```

On Windows, `git status` reads junctions transparently — but committing a junction is rarely
what you want, so the ignore line is the safer default.


## path-from-root

_Sharing a skills directory above the project (monorepos)._

By default `target` (and any `aliases`) must resolve **inside** the project root — the
directory the command runs in, which is where `composer.json` / `skills.json` live. A relative
`target` resolves from there, and `../…` escapes are rejected by a containment guard.

Some repositories keep the Composer project in a **subdirectory** while the coding agent is
launched from the repository root — e.g. a monorepo whose agent (OpenCode, …) reads skills
from a root-level `.agents/skills`:

```
my-monorepo/                  ← agent launched here; skills wanted here
├─ .agents/skills/            ← desired target
└─ packages/api/              ← the Composer project
   ├─ composer.json
   └─ skills.json
```

Running from `packages/api`, a plain `target: .agents/skills` would land in
`packages/api/.agents/skills`, and `../../.agents/skills` would be rejected.

`path-from-root` re-anchors the guard to a **verified ancestor**. You declare where the
project sits relative to the intended outer root:

```jsonc
// my-monorepo/packages/api/skills.json
{
  "path-from-root": "packages/api",
  "target":         ".agents/skills"
}
```

`skills:update` then:

1. climbs that many levels up from the project (`packages/api` → the monorepo root);
2. **verifies** the climb — the project directory must actually end with `packages/api`,
   otherwise the run aborts with `path-from-root … does not match the project location` and
   writes nothing;
3. resolves `target` (and `aliases`) against that root and confines them to it.

Result: skills land in `my-monorepo/.agents/skills`, reached with a plain `target` — no `..`.

- **The guard is widened, not removed.** A `target` or alias that escapes *the re-anchored
  root* is still rejected. `path-from-root` must be a relative path of plain segments (no
  `.` / `..`, not absolute).
- **Portable.** The suffix (`packages/api`) is identical on every machine; only the absolute
  prefix differs, and it is never written into config.
- **Default unchanged.** Omit `path-from-root` and the containment root is the project root,
  exactly as today.


## Trust

AI skills are Markdown instructions executed by an agent. A malicious package could ship a
prompt-injection payload, so the plugin does not copy skills from a donor unless it is
**trusted**.

Effective trust list:

```
builtin ∪ project.trusted ∪ --trust=<pattern> ∪ direct-deps
```

`project.trusted` is the `dependencies.composer.trusted` array from `skills.json` (the
deprecated flat `trusted` key folds into it). `direct-deps` is the set of packages declared
under `require` and `require-dev` in the consumer's root `composer.json`. Setting
`dependencies.composer.trusted-replace: true` drops both implicit sources
(`builtin` and `direct-deps`) from the union, leaving only project trust and `--trust=` —
the explicit-only mode.

| Pattern          | Matches                               |
|------------------|---------------------------------------|
| `vendor/package` | Exact package name.                   |
| `vendor/*`       | Any package in that vendor namespace. |
| `*`              | Every installed package.              |

Bare `vendor` without `/` is rejected as ambiguous.

### Shortcuts

- **Named on the CLI is implicit trust.** `composer skills:update acme/foo` syncs `acme/foo`
  without consulting the trust list. Naming a vendor wildcard (`acme/*`) extends the grant to
  every package matching the pattern.
- **Named is also implicit auto-discovery.** If the named package does not declare
  `extra.skills`, the plugin still scans it for `SKILL.md` files — discovery is enabled for
  that package only.
- **Direct dependencies are implicit trust.** A package the consumer chose to depend on
  (`require` / `require-dev`) does not need a trust pattern: the dependency declaration is
  already a trust decision. Transitive dependencies are still gated by the trust list.
  Setting `dependencies.composer.trusted-replace: true` turns this off for projects that want
  explicit-only trust.

### Built-in trusted vendors

Shipped in [`resources/trusted-composer.txt`](resources/trusted-composer.txt); extended by PR. Other registries (npm, go) will ship their own per-ecosystem files when the corresponding local providers land — see [`spec-remote.md`](spec-remote.md) §8.


## Audit gate

Trust goes by package name. To check what a trusted donor actually ships, add an `audit`
block to `skills.json`: every new or changed skill then passes its steps before a sync
writes it. A blocked skill is not installed, its existing copy stays, and the run exits `1`.

```json
{
    "audit": {
        "steps": [
            { "type": "rules", "words": ["internal-only"] },
            { "type": "skills-sh", "providers": ["agent-trust-hub", "snyk", "socket"] },
            { "type": "command", "run": ["claude", "-p", "--output-format", "json"], "required": true }
        ],
        "fail-on": "fail",
        "exclude": ["my-vendor/*"]
    }
}
```

- `rules` — offline: built-in security checks (hidden Unicode, pipe-to-shell, secret reads,
  prompt-injection phrasing, binaries) plus the project's own regular expressions and words.
- `command` — any program, typically an LLM agent CLI, run in the skill directory; it prints
  a JSON verdict.
- `skills-sh` — verdicts the skills.sh security partners published for the skill; only public
  GitHub repositories are looked up.

Verdicts (`pass` < `unknown` < `warn` < `fail`) are cached in `skills-audit.cache.json`, keyed by
skill content, so an unchanged skill is never audited twice; commit the file to share verdicts
with the team. A step that cannot answer is a failure, not a verdict: it blocks only when the
step is `required`. In CI, `command` and `skills-sh` steps use cached verdicts unless
`"run-in-ci": true`. The full reference ships in the bundled `llm-skills` skill
(`references/audit-gate.md`).


## Donor sources

`llm/skills` reads donors from two axes:

- **Local providers** — walk a manifest the project already owns. Today only `composer`; `npm` and `go` are reserved in the vocabulary but ship later.
- **Remote providers** — fetch an explicit ref from a URL (currently GitHub and GitLab; the format is forward-compatible with Bitbucket, npm registry, Go module proxy, private Packagist, `http`/`zip`). Entries come from the project's own `sources[]` **and** from installed packages' `extra.skills.sources` (see [External sources](#external-sources-extraskillssources)).
- **Local directory donors** — the `dir` adapter reads a directory already on disk (a shared skills folder next to the repo, a monorepo sibling); no fetch, no cache. See [Local directory donors](#local-directory-donors-dir).

The axes coexist. When the same package name arrives via more than one, the later origin wins — project `sources[]` over vendor-declared, either of those over the transitive Composer pickup — and the displaced donor is logged under `-v`.

### `skills:add` — register a remote donor

```bash
composer skills:add acme/skills                               # latest stable, write "^X.Y.Z" — github is the default
composer skills:add acme/skills --ref=v1.2.3                  # pinned tag
composer skills:add 'acme/skills@main'                        # branch HEAD
composer skills:add https://github.com/acme/skills            # full URL; adapter inferred from host
composer skills:add team/skills --from=gitlab                 # GitLab donor (group/project shorthand)
composer skills:add team/skills \
        --host=https://github.corp.example.com                # GitHub Enterprise
composer skills:add team/skills --from=gitlab \
        --host=https://gitlab.corp.example.com                # self-hosted GitLab
composer skills:add acme/skills \
        --skill=code-review --skill=refactor                  # only these two skills
composer skills:add acme/skills --no-sync                     # only edit skills.json
composer skills:add ./skills                                  # local directory donor (dir)
composer skills:add ../shared-skills --skill=deploy           # sibling folder, single skill
```

`--from` defaults to `github` for shorthand input (`owner/repo`). Pass it explicitly only when targeting a different adapter, or override it when the URL host is ambiguous. Full URLs still resolve the adapter from the host — `--from` is only consulted as an override.

The command:

1. parses the input via the resolved adapter (`github` or `gitlab`);
2. resolves the ref — explicit value wins verbatim; without `--ref` the adapter picks the highest stable tag, falling back to the highest prerelease tag, then to the default branch HEAD;
3. downloads the archive into `vendor/llm-skills/cache/...` (gitignored by virtue of vendor);
4. validates that the archive is a donor — either a `composer.json` with `extra.skills.source`, or (for bare skill repos) at least one `SKILL.md` found by [auto-discovery](#auto-discovery);
5. upserts the entry into `skills.json` `sources[]` (stable-sorted by `(from, host, package)`, atomic write — falls back to `unlink + rename` on Windows where `rename()` refuses to overwrite an existing destination);
6. runs a single-entry sync so the new skills land in the target right away — same ergonomics as `composer require`. Suppress with `--no-sync`.

| Option        | Description                                                                                                   |
|---------------|---------------------------------------------------------------------------------------------------------------|
| `<input>`     | Shorthand `owner/repo`, shorthand with `@ref`, a full URL, or a local directory path (`./skills`, `../shared`, an absolute path). |
| `--from=ID`   | Adapter id (`github`, `gitlab`, `dir`, …). Defaults to `github` for shorthand; inferred from the URL host for a full URL; inferred as `dir` when the input opens with a path prefix. |
| `--host=URL`  | Override the adapter's default host (GitHub Enterprise, self-hosted GitLab, private Packagist).               |
| `--ref=REF`   | Pin a tag, branch, SHA, or Composer-style constraint (`^1.2.3`). Without this, the cascade above runs.        |
| `--skill=NAME`| Restrict the donor to a specific skill directory. Repeatable. Names accumulate across consecutive `skills:add` calls. Without the flag, every skill the donor ships is synced. |
| `--no-sync`   | Skip the automatic single-entry sync after writing `skills.json` (or `skills.local.json` with `--local`).      |
| `--local`     | Write the entry to `skills.local.json` instead of `skills.json`. See [Personal overrides](#personal-overrides-skillslocaljson). |

Stored entries look like:

```jsonc
{
  "sources": [
    { "from": "github", "package": "acme/skills", "ref": "^1.2.0" },
    { "from": "github", "package": "team/internal-skills",
      "host": "https://github.corp.example.com", "ref": "^1",
      "skills": ["code-review", "refactor"] }
  ]
}
```

The composite key is `(from, host, package | url)`: same triplet = upsert in place, different = append. Manual edits are fine — the next `skills:add` normalises the order.

#### Per-entry skill allowlist

A donor often ships more skills than you want in a given project. The optional `skills` field on each `sources[]` entry narrows the donor to a named subset:

- **Absent / omitted** → sync every skill the donor ships (legacy behaviour).
- **Non-empty list of names** → only those skills are copied; the rest are silently skipped.
- **Empty list (`"skills": []`)** → the donor is registered but no skills are pulled from it. Useful for staging a donor before opting into its content or for temporarily disabling a donor without deleting the entry.
- Names that do not exist in the fetched archive emit a `-v` warning (`skill "X" declared in the skill allowlist but not found in the donor`) so typos surface without aborting the sync. An allowlist none of whose names match leaves the donor contributing nothing, so an unscoped `--clean` refuses to run, and `skills:add` refuses to register it.

`skills:add --skill=NAME` is the CLI surface: pass `--skill` repeatedly to build the list. The flag is **additive on upsert** — running `skills:add` again on the same entry adds the new names to whatever was already stored. A follow-up `skills:add` without `--skill` does **not** touch the existing allowlist (whether it was a populated list or an explicit empty one). Removing a name or clearing the allowlist entirely is a manual edit of `skills.json`.

### Local directory donors (`dir`)

The `dir` adapter registers a directory already on disk as an explicit donor — a shared skills folder next to the repo, a monorepo sibling, or a working copy you are iterating on. There is no fetch, no cache, and no ref: the directory is read live on every sync, so edits show up on the next `skills:update` with nothing to invalidate.

```jsonc
{
  "sources": [
    { "from": "dir", "path": "./skills" },
    { "from": "dir", "path": "../shared-skills", "package": "myorg/shared", "skills": ["deploy"] }
  ]
}
```

`skills:add` selects the adapter from the input shape — a path opening with `./`, `../`, `/`, `\`, or a Windows drive letter (`X:`) is treated as a directory; `--from=dir` forces it for a bare name:

```bash
composer skills:add ./skills                       # relative to the project root
composer skills:add ../shared-skills --skill=deploy
composer skills:add /srv/team/skills               # absolute path
composer skills:add D:\team\skills --from=dir
```

- **Path resolution.** A relative `path` resolves from the project root (the same anchor `target` uses); absolute paths (including Windows drive letters) are honoured as-is. `..` segments and locations outside the project root are allowed — a `sources[]` entry is an explicit act of trust. The stored `path` is kept as typed (normalised to forward slashes).
- **A directory that contains the target.** The skills in the target are installed copies, so they never count as skills of a donor whose directory holds the target, such as the project itself (`{"from": "dir", "path": "."}`). Discovery looks past them: a conventional container that holds nothing but the target's copies counts as empty, so the donor's own skills are found as they would be with an empty target. A skill kept only in the target, hand-written or not, is therefore no skill of that donor: an allowlist naming it reports it as not found, and an unscoped `--clean` deletes it when the donor has skills elsewhere. When the copies in the target are all the skills it has, the donor contributes nothing: an unscoped `--clean` refuses to run, and `skills:add` refuses the directory. A donor that is the target, or lies inside it, keeps its skills there: they are sources, and the sync leaves them in place.
- **Package name.** The donor's name is the entry's `package` override if present, else the directory's own `composer.json` `name`, else it is derived from the resolved path as `<parent>/<basename>` lowercased (e.g. `.../testo/skills` → `testo/skills`).
- **Implicit trust.** Like every `sources[]` entry, a `dir` donor is trusted by declaration — you typed the path, so its skills sync without a `trusted` listing.
- `url`, `host`, and `ref` are not applicable and are rejected (there is no host and no version concept); the per-entry `skills` allowlist behaves exactly as for other adapters. A `path` that does not exist at sync time degrades to a `-v` warning and is skipped, but an explicit `skills:add` of a missing directory is refused up front (a missing directory at add time is a typo).

### Authentication

Remote adapters reuse Composer's `auth.json` / `COMPOSER_AUTH` plumbing — no new credential surfaces. A GitHub token configured for `composer require` works as-is for `skills:add`.

**Self-hosted GitLab.** A private GitLab project answers unauthenticated API calls with `404 Project Not Found` (it hides private projects rather than returning `401`), so the fetch fails until Composer has a token *and* knows the host is a GitLab instance. Composer only attaches the token to hosts listed in `gitlab-domains`:

```bash
composer config --global gitlab-domains gitlab.example.com
composer config --global gitlab-token.gitlab.example.com <personal-access-token>   # scope: read_api
```

Public projects (and everything on `gitlab.com`) need no setup.

### Archive safety

Remote archives are downloaded from a user-configurable `host`, so every zip entry name is validated **before** extraction. Absolute paths (`/foo`, `C:/foo`), `..` segments (`../etc/passwd`), backslash-rooted paths (`\\server\share`), and NUL bytes are rejected as a malformed archive; the fetcher emits a per-ref `-v` warning and never writes to disk. The scratch directory used during extraction is cleaned in a `finally` regardless of success.

### `--from=ID` filter on sync

```bash
composer skills:update --from=composer    # only local Composer donors
composer skills:update --from=github      # only remote GitHub donors
```

The id matches `dependencies.{id}` keys and `sources[].from` values. Each donor's provenance is set at the source: `ComposerProvider` tags `composer`; `SourceProvider` tags the entry's `from`. The filter is a simple equality check on that tag.

### Dependency walk toggles

```jsonc
{ "dependencies": { "composer": false } }    // disable Composer discovery entirely
```

`dependencies.composer` defaults to `true` (transitive Composer packages are scanned for donors). Set it to `false` — either the bool short form above or `{ "composer": { "enabled": false } }` — to stop scanning, useful when the project wants its donors purely from `sources[]`. The per-manager `trusted` / `trusted-replace` fields configure which of those scanned packages are allowed to ship skills (see [Trust](#trust)).

For the full architectural rationale, the version-resolution cascade, the cache layout, and the multi-registry trust model, see [`spec-remote.md`](spec-remote.md).


## Auto-discovery

When a package does not declare `extra.skills` but ships `SKILL.md` files anyway, `llm/skills`
picks up the skills inside. This is **on by default** — a package shipping skills is taken at
its word, and [trust](#trust) is what decides whether they are copied, exactly as for a
declared donor.

To sync only what packages declare explicitly, turn it off:

- `--no-discovery` flag on the command line (for a single run);
- `"discovery": false` in `skills.json` (always off).

With discovery off, naming a package as a positional argument still opts that one package in
(see [Shortcuts](#shortcuts)).

### How skills are found

Discovery looks for the *files* (`SKILL.md`), not a single hard-coded folder, so skills are
found wherever a package keeps them. A directory holding a `SKILL.md` **is** a skill; the
scanner never descends into one (a skill cannot contain a nested skill).

1. **Well-known roots first.** Each of these conventional roots is probed, and inside it both
   the flat layout (`<root>/<name>/`) and the one-level catalog layout
   (`<root>/<category>/<name>/`) are accepted:

   ```
   .agents/skills/   .claude/skills/   .cursor/skills/   skills/   resources/skills/
   ```

2. **Recursive fallback.** Only if *none* of those roots yields a skill does the scanner walk
   the rest of the package tree to find `SKILL.md` files in non-conventional locations (e.g.
   `maintenance/skills/<name>/`). The walk is bounded — it caps depth and skips `vendor/`,
   `node_modules/`, `.git/`, hidden directories, and nested packages (any directory with its
   own `composer.json`).

All of these are discovered (no `extra.skills` anywhere):

```
acme/skills-undeclared/        # flat, well-known root
└── skills/
    └── auto-skill/SKILL.md

nested/skills-tree/            # multiple roots + catalog layout
├── .claude/skills/
│   └── hidden-claude/SKILL.md
└── skills/
    └── php/
        └── hidden-catalog/SKILL.md

acme/maintenance/              # recursive fallback (nothing in a well-known root)
└── maintenance/skills/
    └── triage/SKILL.md
```

```bash
composer skills:update                        # picks up every skill above
composer skills:update --no-discovery         # picks up none of them
composer skills:update acme/skills-undeclared # picks up auto-skill only (named ⇒ trust + discovery)
```

The same scan powers `skills:add` for remote repositories that ship bare skills without a
Composer manifest. A remote or `dir` repository can also be one skill itself, with `SKILL.md` at
its root. A skill found at most two levels below the root (`pdf/`, `skills/pdf/`) still makes the
repository a catalog, its root `SKILL.md` an index. Otherwise every `SKILL.md` below the root,
including in `resources/skills/`, `.agents/skills/` and other agent directories, is part of the root
skill, not a skill of its own. Its target directory is the `name` from the frontmatter, or, when
`name` is not a lowercase, hyphenated name of up to 64 characters, the last segment of the donor's
package name: the `composer.json` `name`, an entry's `package`, or else the repository or directory
name. When neither can be a directory name, the skill is skipped with a warning.

In a remote or `dir` repository, a skill under a hidden directory, such as a committed installed
copy in `.claude/skills/`, gives way to a visible skill of its name in `skills/` or
`resources/skills/`, and of several hidden copies of one skill only one is installed. Two visible
skills of one name still conflict. Without a root `SKILL.md`, a skill in a hidden container stops
the search for skills outside the conventional folders, so a visible `pdf/` next to
`.claude/skills/pdf/` is not found and the hidden copy is installed.

A skill is never installed, from any donor, when its directory name is hidden (starts with a dot),
looks like a Windows short name (`SKILLS~1`), or is a name Windows rewrites or rejects, such as
`foo.` or `con`. A non-ASCII name such as `Über` is also skipped unless PHP has both the
`mbstring` and `intl` extensions: without `mbstring` a namesake differing only in letter case
(`über`) would not be reported as a conflict, and without `intl` neither would one differing only
in Unicode composition. The Symfony polyfills that Composer ships stand in for `intl` here, but not
for `mbstring`.

Auto-discovered donors still pass through the trust filter unless they were named on the CLI.
A junction or symlink that escapes the package root is silently rejected.


## Sync behaviour

- **Per-skill replace.** Each skill the run writes replaces its directory in the target as a
  whole: the donor is the source of truth, so a file it dropped, a local edit and a file you
  added inside the skill all go. A skill directory the run does not write — a hand-written
  skill, or one of a donor left out of this run — stays untouched. A donor skill whose name
  matches a hand-written skill in the target replaces it too. A directory without a
  `SKILL.md` is no installed skill: a donor skill of the same name is copied into it, and
  nothing in it is deleted. The same holds when the donor's copy has no `SKILL.md`. A skill directory the sync cannot fully delete first (a file held
  open on Windows, a permission error) is reported as `[remove-failed]` and copied over; only
  an explicit `--clean` fails the run for it.
- **Idempotent.** Running `skills:update` twice produces the same state with no errors.
- **Never writes through a link in the target.** A skill directory that is a symlink or
  junction, such as `.agents/skills/pdf` pointing at a local checkout of your own skill, is
  left as it is: nothing is copied into it, and it is reported as a `[skip]` line on every
  sync. A link deeper inside a synced skill, such as a linked `pdf/scripts`, goes with the
  replaced skill directory: the link itself is removed, never what it points at, and the
  donor copy takes its place. Where the directory is copied into instead of replaced (no
  `SKILL.md` on either side, a source inside it, a donor copy that cannot be read in full, a
  failed removal), a deeper link is left as it is and
  reported as `[skip]` by the real run only, since a dry run does not walk the skills. A
  skill whose directory is such a link is not counted as synced,
  and `skills:show` lists it under `Skipped:` as `target-is-link` instead of comparing it with
  the donor. The exception is a skill directory linked to that skill's own source: it already
  holds what the donor ships, so it counts as in place, with no `[skip]` line. `--dry-run`
  reports a linked skill directory. When `--clean` deletes a linked skill, it
  removes the link itself, never what it points at, and installs a fresh copy in its place.
  `--dry-run --clean` assumes that removal succeeds: if the real run cannot remove the link, it
  reports the failed removal and skips the link instead. A hard-linked file in the target is
  replaced with a new file, so its other names keep their content; this matters only where the
  directory is copied into instead of replaced.
- **Transactional on conflicts.** If two donors declare a skill with the same directory name,
  sync aborts *before* touching the filesystem; nothing is written. Every offending package is
  listed in the output. A scoped run (`skills:update <package>`, `--from`, the sync after
  `skills:add`) and `skills:show <package>` also check the skills of the trusted donors they
  leave out, since writing a namesake would overwrite what a full run installs. When the sync
  after `skills:add` aborts this way, the new entry is not kept in `skills.json`.
- **Grouped output.** Copied skills are grouped by donor package; trailing `[skip]` and
  `[hint]` blocks summarise what was left out and how to opt in.

### Clean install

A plain sync replaces only the skills it writes, so a skill no donor ships any more stays in the
target: one renamed upstream, or a whole directory left behind by a package that is no longer a
dependency. `--clean` removes the installed skills before copying, so what lands is exactly what
the donors ship right now.

```bash
composer skills:update --clean                    # wipe every skill in the target, reinstall all
composer skills:update acme/skills-pro --clean    # reinstall just this donor's skills
composer skills:update --clean --dry-run          # list what would be removed
```

What gets deleted depends on whether the run is scoped:

| Run | Deleted |
|-----|---------|
| No package filter and no `--from` | every directory in the target holding a `SKILL.md` |
| Scoped by `<package>` or `--from` | only the skills this run reinstalls |

A scoped run does not install the donors it filtered out, so it restricts itself to what it is
able to write back — otherwise `skills:update acme/skills-pro --clean` would take another
donor's skills with it.

> **Unscoped `--clean` deletes skills you wrote by hand** if they live in the target directory.
> Nothing on disk distinguishes them from a synced copy. In an interactive terminal the command
> lists what it is about to remove and asks first; under `--no-interaction` (CI, `post-update-cmd`)
> it proceeds without asking. This holds even when the directory holding the target is itself
> registered as a donor, such as the project with `{"from": "dir", "path": "."}`: whatever sits in
> the target counts as an installed copy, never as that donor's skill, so keep hand-written
> skills outside the target, for example in `skills/` or `my-skills/`.

Three things `--clean` refuses or leaves alone:

- An **unscoped** run aborts with a non-zero exit, before deleting anything, when a donor
  contributed nothing this time: a source that would not resolve, a `dir` source whose only
  skills are the copies in the target, a `sources[]` entry whose `extra.skills` block is
  rejected, a declared source directory that is missing from the installed package, a donor
  whose every skill is refused for its directory name, or an allowlist that names none of the
  donor's skills. Its skills are not in this run, so the wipe could not put them back. The
  output above the refusal says why each such donor contributed nothing: a `[failed]` row, or
  the `[skip]` lines of its refused skills. A scoped run proceeds: it only deletes what it
  reinstalls, so one broken package cannot block the narrow `--clean` that works around it.
- An unreadable target directory aborts for the same reason — an empty listing there would be
  reported as a wipe that never happened.
- Files in the target that are not skill directories are never touched, and neither are the
  configured aliases, which are re-pointed at the target as usual after the copy.

#### Clean by default

To keep the target an exact mirror of the donors without remembering the flag, set it in
`skills.json`:

```json
{ "clean": true }
```

Every sync then runs as `--clean` does — auto-sync after `composer install` / `update`, the sync
`skills:init` and `skills:add` run, and a plain `skills:update`. `--no-clean` skips the clean for
a single run. The key is read from `skills.json` only: inline `extra.skills` in `composer.json` describes
the package to its consumers, so a `clean` there is ignored.

A clean that comes from the config runs unattended, the way `composer update` does:

- It never asks, even in an interactive terminal. An explicit `--clean` still asks.
- Where an explicit unscoped `--clean` would refuse because a donor contributed nothing, it
  reinstalls only the skills this run writes and keeps the rest, with a `clean narrowed`
  warning. A target it cannot read is synced without the clean instead.
- A skill it cannot delete is reported and copied over, without failing the run.
- It applies to the configured target only. A run with `--target` pointing elsewhere skips the
  clean unless `--clean` is passed as well.

The warning above applies in full: an unscoped run wipes every skill directory in the target,
hand-written ones included. `skills:init` asks about `clean` as its last question and proposes
`true` only when the chosen target holds no skills yet; for a target that already holds skills
it proposes `false` and says why. `--quick` and a non-interactive `init` take that proposal unless `--clean` or `--no-clean` is passed. A `--force` re-run keeps the existing value only for the same target.
