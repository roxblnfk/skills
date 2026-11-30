# Audit gate

Contents: what the gate does · configuration · steps · verdicts and blocking · cache · CI ·
`exclude` · personal overrides · `skills:audit`.

## What the gate does

With an `audit` block in `skills.json`, every sync sends each **new or changed** skill —
its content differs from the copy in the target — through the configured steps before
copying it. A skill whose installed copy already matches passes without an audit.

- A **blocked** skill is not written; its installed copy, if any, stays — under a clean
  too. The line is `[audit-blocked] <donor>:<skill>: <reason> — not installed`, followed by
  the findings, and the run exits `1`. Auto-sync failures never fail Composer.
- Skills of `llm/skills` itself are never audited: the plugin already runs with the
  user's privileges.
- The gate comes after trust: an untrusted donor is still skipped before any audit.

## Configuration

```json
{
    "audit": {
        "steps": [
            { "type": "rules" },
            { "type": "skills-sh", "providers": ["agent-trust-hub", "snyk", "socket"] },
            { "type": "command", "run": ["claude", "-p", "--output-format", "json"], "required": true }
        ],
        "fail-on": "fail",
        "cache": "skills-audit.cache.json",
        "run-in-ci": false,
        "exclude": ["acme/*", { "package": "*", "skill": "my-*" }]
    }
}
```

| Key | Default | Meaning |
|---|---|---|
| `steps` | `[]` | Steps in run order; an empty list turns the gate off |
| `fail-on` | `fail` | `unknown`, `warn` or `fail`: that verdict or a worse one from any step blocks the skill |
| `cache` | `skills-audit.cache.json` | Verdict cache, relative to the project root |
| `run-in-ci` | `false` | Run `command` and `skills-sh` steps in CI ([CI](#ci)) |
| `exclude` | `[]` | Skills installed without an audit ([`exclude`](#exclude)) |

Strict like the rest of `skills.json`: an unknown key, a wrong type or a regular
expression that does not compile fails every command.

## Steps

Keys every step takes:

| Key | Default | Meaning |
|---|---|---|
| `type` | — | `rules`, `command` or `skills-sh` |
| `id` | the type | Name in output and in the cache; two steps of one type need distinct ids |
| `required` | `false` | A step that fails to answer blocks the skill ([failures](#verdicts-and-blocking)) |
| `ttl` | per type | How long a cached verdict stays valid: seconds or `"30s"`, `"15m"`, `"12h"`, `"7d"`; `null` keeps it until its inputs change |
| `retry` | per type | `{ "attempts": 3, "delay": "1s", "backoff": 2, "max-delay": "30s" }`; a `Retry-After` answer sets the wait |

### `rules` — offline checks

| Key | Default | Meaning |
|---|---|---|
| `builtin` | `true` | The checks of `scan-skill.php`: hidden Unicode, pipe-to-shell, decode-and-run, secret reads, persistence, injection phrasing, binaries, padding |
| `patterns` | `[]` | Regular expressions without delimiters, matched per line of every text file. A string, or `{ "regex", "severity", "message", "code", "ignore-case" }`; `{match}` in `message` is the matched text |
| `words` | `[]` | Words or phrases, case-insensitive, on word boundaries. A string, or `{ "word", "severity" }` |

`severity` is `error` (default), `warn` or `info`. Any `error` finding makes the verdict
`fail`, any `warn` makes it `warn`, else `pass`. Defaults: no TTL, one attempt.

### `command` — an LLM agent or an external scanner

| Key | Default | Meaning |
|---|---|---|
| `run` | — | Program and arguments as a list, never a shell string |
| `prompt` | built in | Written to standard input. The built-in prompt asks the agent to read every file without running any, and to answer with the JSON below |
| `timeout` | `300` | Seconds or a duration |

The program starts in the skill directory. `{dir}`, `{name}` and `{package}` in `run` and
`prompt` become the skill directory, name and donor; the same values are in
`SKILL_AUDIT_DIR`, `SKILL_AUDIT_NAME`, `SKILL_AUDIT_PACKAGE`. Standard output must hold

```json
{"status": "pass|warn|fail|unknown",
 "findings": [{"severity": "ERROR|WARN|INFO", "code": "...", "message": "...", "file": "SKILL.md", "line": 3}]}
```

alone, in a fenced block, or as the string `result` of a wrapper object — the shape
`claude -p --output-format json` prints. A non-zero exit, a timeout or an output without
that object is a failure. Defaults: no TTL, one attempt; the verdict is also redone when
`llm/skills` is updated, since the built-in prompt ships with it.

### `skills-sh` — registry verdicts

The security partners of skills.sh (Gen Agent Trust Hub, Socket, Snyk, Runlayer,
ZeroLeaks) publish a verdict per skill after it is first installed through the `skills`
CLI.

| Key | Default | Meaning |
|---|---|---|
| `providers` | all | Slugs to consider: `agent-trust-hub`, `socket`, `snyk`, `runlayer`, `zeroleaks` |
| `legacy-fallback` | `true` | When the documented API refuses an anonymous request, ask the endpoint the official CLI uses |

- The skill is looked up by its frontmatter `name` and the GitHub `owner/repo` it comes
  from: the source URL of a Composer package, or a github.com `sources[]` entry or vendor
  source. Any other donor — GitLab, GitHub Enterprise, `dir` — gets `unknown`.
- A repository must be public before its name leaves the machine: a package served by
  packagist.org counts as public; any other is checked with an anonymous GitHub API call.
  A private repository gets `unknown` and is never sent to skills.sh.
- No published audit is `unknown`. The verdict is the latest audit of that skill, not of
  the exact content being installed.
- The worst provider verdict is the step verdict. Defaults: TTL one day, three attempts.

## Verdicts and blocking

Verdicts from best to worst: `pass` · `unknown` · `warn` · `fail`. `unknown` is an answer
without an opinion, such as a registry that never scanned the skill.

- The first verdict reaching `fail-on` blocks the skill, and the remaining steps do not
  run — order cheap steps first.
- A **failure** — timeout, unreachable service, crashed command — is not a verdict. It is
  retried by `retry`, then reported as `[audit] … step "x" failed after N attempt(s)`. A
  `required` step's failure blocks the skill; any other is left out of the decision.
- When no step answered and none is required, the skill is installed with
  `[audit] … not audited — no step gave a verdict`.
- `-v` lists every passed skill with its verdicts and findings; `-vv` adds `INFO` findings.

## Cache

Verdicts are kept in the `cache` file, keyed by skill content hash and step id. A cached
verdict is reused while the step configuration is unchanged, `llm/skills` is the same
version (for `rules` with `builtin` and for `command`), and its age is under the step's
`ttl`. Failures are never cached; `--dry-run` writes nothing.

Commit the file to share one audit with the team and with CI; git-ignore it to have every
developer audit on their own. A malformed file is reported and rebuilt.

## CI

Where the `CI` variable is set (to anything but empty, `0` or `false`), `command` and
`skills-sh` steps do not run unless `"run-in-ci": true`. A cached verdict is still used;
without one the step is skipped (`-v` says so), and a `required` step then blocks.
`rules` steps always run. The pattern for CI: commit the cache and run `skills:audit`
locally before pushing a dependency change.

## `exclude`

Skills installed without an audit, for skills the project owns:

- A string is a donor pattern over the donor name `skills:show` prints — `acme/skills-pro`,
  `acme/*`; a `dir` source goes by its entry's `package`, else its `composer.json` name,
  else `<parent dir>/<dir>`.
- `{ "package": "<pattern>", "skill": "<pattern>" }` narrows to skill directory names.
- `*` matches any run of characters; everything else is literal.

## Personal overrides

In `skills.local.json` every `audit` key overrides the shared one. `steps` and `exclude`
replace the shared list unless they hold the string `"..."`, which stands for that list:
`["...", {…}]` appends a step, `[{…}, "..."]` prepends one. A local file can therefore
also replace the team's steps or set `"fail-on": "fail"` back — tell the user when you
write either.

## `skills:audit`

`composer skills:audit [<packages>...]` audits the skills `skills:update` would install,
selected by the same package filter, `--trust`, `--from` and discovery flags, and writes
nothing but the cache.

- By default every such skill is audited; `--changed` limits it to the new and changed
  ones, as a sync does; `--installed` audits the copies in the target instead, hand-written
  skills included.
- `--no-cache` runs every step again instead of reusing cached verdicts, and the fresh
  verdicts replace the cached ones — for a model or prompt change the fingerprint does
  not see, or a registry verdict refreshed before its `ttl`.
- Without an `audit` block it runs the built-in rules alone.
- Prints one line per skill and `[audit] N skill(s) audited, M blocked`; exits `1` when a
  skill is blocked.
