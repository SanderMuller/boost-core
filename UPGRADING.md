# Upgrading

Breaking changes per major/minor bump.

> **Standing note — a `composer update` can produce a guidance-file diff to commit.** Since 0.12 the agent-guidance files (today `AGENTS.md`/`GEMINI.md`) are boost-owned but **tracked** (committed, not gitignored), and the post-install/update hook runs a sync. So when a dependency update changes synced content (a vendor ships a new skill/guideline, or boost-core's own output changes), the next `composer update` rewrites those tracked files → a dirty working tree you commit alongside the dependency bump. This is expected, not drift: the sync is a no-op when nothing changed (so the tree only goes dirty on a real content change), and the diff is reviewable. Commit it as part of the update.

## 1.15 → 1.16

### PHP 8.4 is the minimum

boost-core 1.16 requires PHP 8.4. On PHP 8.3, Composer keeps 1.15 installed.

### Conventions tokens in subagents are filled in

`boost sync` now resolves a `boost:conv` token in a subagent body. Earlier versions
copied it as it was. A token that does not resolve now fails the sync, so correct its
path or give it a visible default.

## 1.12 → 1.13

### User-scope skills are flat and end in `-user`

`boost sync --scope=user` used to write each skill to
`~/.{agent}/skills/<vendor>__<package>/<skill>/SKILL.md`. Claude Code does not
find a skill in that nested folder, so only a package whose one skill had the
package's own name showed up, and under the name `<vendor>__<package>`.

Each skill now lands at `~/.{agent}/skills/<skill>-user/SKILL.md`:

| Was (1.12) | Now (1.13) |
|---|---|
| `/sandermuller__repo-init` | `/repo-init-user` |
| `~/.claude/skills/sandermuller__boost-skills/write-spec/` (not found by Claude Code) | `/write-spec-user` |

The `-user` suffix keeps a user-scope copy from hiding a project skill of the
same name. References between one package's published skills are renamed too.

On the first user-scope sync after the upgrade:

- The flat folders are written, and the old nested copies are deleted. A nested
  file you edited stays.
- Skills of multi-skill packages that Claude Code could not see before become
  visible. `sandermuller/boost-skills` alone publishes 36. To publish only some,
  list them in `~/.boost/user-scope.php` (below) and sync again.
- A file of your own at a target path (for example a hand-made
  `~/.claude/skills/write-spec-user/SKILL.md`), or a symlink there, stops that
  package's sync with an error. Rename or remove it.

Remove the workarounds that the new layout replaces:

- symlinks you made in `~/.{agent}/skills/` to skills in the global Composer
  `vendor/` folder, or each skill shows twice (`interview` and `interview-user`);
- a leftover `~/.{agent}/skills/<package-basename>/` folder from before 0.4. The
  0.3 → 0.4 migration no longer runs.

### Choose user-scope skills in `~/.boost/user-scope.php`

```php
<?php

return [
    'skills' => [
        'sandermuller/boost-skills' => ['interview', 'promptimize', 'write-spec'],
    ],
];
```

A package with no entry still publishes all its skills. See
[Choose user-scope skills](https://sandermuller.github.io/boost-core/guide/automating-sync#choose-user-scope-skills).

## 1.11 → 1.12

### Claude Code guidance moves from `CLAUDE.md` to `AGENTS.md`

Claude Code reads `AGENTS.md` natively since v2.1.277. boost-core now writes the Claude Code guidance to `AGENTS.md`, the same file Codex, Amp, and the other agents read. laravel/boost made the same change ([laravel/boost#1032](https://github.com/laravel/boost/pull/1032)). The `## Project Conventions` block moves with it.

On the first sync after the upgrade:

- A `CLAUDE.md` that boost wrote since 0.13 (recorded in the sync manifest) and that you did not edit is deleted. Commit the deletion together with the new or changed `AGENTS.md`.
- A `CLAUDE.md` you wrote or edited stays. boost does not delete it.
- A marker-bounded `CLAUDE.md` from before 0.12, or any `CLAUDE.md` in a project with `withGitignoreManagement(false)`, also stays. Remove it by hand.

By default Claude Code skips `AGENTS.md` while a `CLAUDE.md`, `.claude/CLAUDE.md`, or `CLAUDE.local.md` exists. `boost sync` and `boost doctor` show a warning in that case. Do one of these:

- Add an `@AGENTS.md` line to `CLAUDE.md` (`@../AGENTS.md` in `.claude/CLAUDE.md`). This also works on Claude Code versions before v2.1.277.
- Move the content into `.ai/guidelines/` and delete `CLAUDE.md`.
- Set Claude Code's **Project instructions** setting to `claude-md-and-agents-md`.

Team members on a Claude Code version before v2.1.277 do not read `AGENTS.md`. Update Claude Code, or keep a `CLAUDE.md` that contains `@AGENTS.md`.

## 0.20 → 0.21

> **⚠️ Migrate your `emit()` signature FIRST.** If you ship a `FileEmitter`, change its `emit()` signature to `iterable` BEFORE you bump boost-core to 0.21+. A still-`?EmittedFile` implementation **hard-fatals** the moment boost-core loads your class (`Declaration … must be compatible with FileEmitter::emit(): iterable`) — a raw PHP fatal at sync startup, not a graceful diagnostic, so it blocks the entire sync. Do this one edit before anything else in this upgrade.

### `FileEmitter::emit()` now returns `iterable<EmittedFile>` (breaking)

A `FileEmitter` can now emit **more than one file** per sync. The return type changed from `?EmittedFile` to `iterable<EmittedFile>` (return an empty iterable to skip):

```php
// before
public function emit(SyncContext $ctx): ?EmittedFile
{
    return new EmittedFile('.mcp.json', $json);   // or null to skip
}

// after
public function emit(SyncContext $ctx): iterable
{
    return [new EmittedFile('.mcp.json', $json)]; // or [] to skip; or [$a, $b, …]
}
```

Each emitted file is validated, written, and reported independently (one `EmitterResult` per file). This is a pre-1.0 shape change so the contract can be frozen at 1.0 without blocking multi-file emitters.

## 0.19 → 0.20

### `withTags()` now takes an array (breaking)

`BoostConfigBuilder::withTags()` was variadic; it now takes a single `array`, matching every other `with*()` collection setter. Update your `boost.php`:

| Was | Now |
|---|---|
| `->withTags(Tag::Php, Tag::Jira)` | `->withTags([Tag::Php, Tag::Jira])` |
| `->withTags('php', 'jira')` | `->withTags(['php', 'jira'])` |
| `->withTags(Tag::Php)` | `->withTags([Tag::Php])` |

`boost install`'s tag picker now writes the array form. **You must update an existing variadic `withTags(...)` by hand** — a stale variadic call throws a `TypeError` at the point `boost.php` is loaded (during `require`), which is *before* any tooling could rewrite it, so there is no automatic migration on this path. Since 0.23.0 boost-core catches that load-time failure and surfaces it as a clear `InvalidBoostConfigException` ("wrap the arguments in an array — `->withTags([...])`") instead of a raw fatal that aborts `composer update`, but the fix is still the one-line hand-edit above.

### Plugin contracts locked — no action

`FileEmitter` and `SkillRenderer` (with the DTOs `SyncContext`, `EmittedFile`, `RenderContext`) are now `@api`, locked for the `1.x` line — no longer `@experimental`. If you built against them you no longer need to pin an exact boost-core version. This supersedes the "pin to an exact version" advice in the older entries below.

### Engine internals are now `@internal` — no action for normal use

Every engine class (`Sync\`, `Discovery\`, `Conventions\`, `Commands\`, the `Skills\` internals, …) is now marked `@internal` and excluded from the semver promise — see [`PUBLIC_API.md`](PUBLIC_API.md). Normal consumers only touch the `boost.php` authoring API, the CLI, and the plugin contracts, none of which changed here. If you imported an engine class directly, it may now change in any release.

> Entries for 0.7 → 0.19 are omitted — those bumps were additive / observability work, with any migration noted in their [release notes](https://github.com/sandermuller/boost-core/releases). 0.20 is the first action-required change since 0.12.

## 0.6 → 0.7

0.7.0 adds four additive surfaces — no migration required for the routine case.

### `vendor/bin/boost where` — skill origin tracing

New CLI command. Lists every resolved skill grouped by origin (`.ai/` host, scanned vendor packages, remote skill sources), with a `(shadows <vendor>)` annotation on host overrides that shadow an allowlisted vendor's skill of the same name. Same resolution pipeline as `boost sync --check` (tag-filtered, collision-resolved). Caller-injected skills (the wrapper pattern, e.g. `project-boost-laravel`) are NOT visible — wrapper packages own their own inspection surface.

```bash
vendor/bin/boost where
```

Complements `boost tags` and `boost doctor`. No `boost.php` change required.

### `withRemoteSkills(...)` — declarative non-Composer sources

Declarative consumption of non-Composer skill sources (GitHub bundle releases, single-skill repos, mega-repo subdirs).

Two operational notes for consumers who adopt the new API:

- **First sync hits the network.** Fetched archives are cached on disk so subsequent syncs are offline-fast, but the cold sync downloads each declared source. Anonymous GitHub access caps at 60 requests/hour — set `BOOST_GITHUB_TOKEN` (any token with `public_repo` scope) to lift it to 5000/h. CI runs that resolve `withRemoteSkills(...)` cold should always export the token.
- **`BOOST_REMOTE_STRICT=1`** escalates any remote-source failure (network unreachable, malformed archive, name-mismatch) to an aborting error. Default is warn-and-skip. Recommended for CI; leave unset for local dev.

`boost doctor` lists every declared remote source, flags moving refs (`'main'`, `'latest'`, branch names) with a `⚠`, and reports per-skill cache presence — all offline.

Removing a skill from `withRemoteSkills(...)` prunes its agent-dir output on the next sync; removing an entire source prunes every skill it last contributed. The pruning state lives at `<project>/.boost-remote-manifest.json`, auto-added to the managed `.gitignore`.

### `SkillRenderer` plugin — Blade/Twig/Mustache support

`@experimental` plugin contract for rendering template-flavored skills (`SKILL.blade.php`, `SKILL.twig`, …) before per-agent fan-out. **Zero-action upgrade** for projects with `.md`-only skills — the default registry is `PassthroughRenderer` claiming `.md`, behavior bit-identical to pre-renderer boost-core.

Two notes for consumers building their own renderer or extending boost-core:

- **`SkillLoader::__construct()` signature is unchanged**, but `SkillLoader::load()` gained an optional `?SkillRendererDispatcher $renderers = null` parameter (default = passthrough-only) and a `&array $errors = []` out-param for render failures. External code that calls `load()` directly is unaffected unless it wants to register a non-default renderer or capture errors.
- **`BOOST_RENDER_STRICT=1`** escalates renderer exceptions to an aborting `SkillRenderException`. Kept separate from `BOOST_REMOTE_STRICT` so a project can pin one strict and the other lenient.

The renderer contract is `@experimental` — pin to an exact boost-core version if building against it. Lock-in happens after a second non-trivial consumer from a different problem domain validates the shape, mirroring the `FileEmitter` plugin lock-in criteria.

### `SyncEngine::sync()` accepts caller-injected skills, guidelines, renderers

Three new optional parameters for wrapper packages whose source layout `VendorScanner` cannot reach (laravel/boost's `.ai/<pkg>/...` is the motivating case — `sandermuller/project-boost-laravel` uses this seam):

```php
$engine->sync(
    projectRoot: __DIR__,
    injectedVendorSkills: ['laravel/boost' => $skills],
    extraSkillRenderers: [new BladeRenderer],
    injectedVendorGuidelines: ['laravel/boost' => $guidelines],
);
```

All three default to `[]`. Existing call sites (`sync($root)`, `sync($root, checkOnly: true)`, etc.) are unchanged. Same-vendor name collisions between injected and scanned skills throw explicitly — `SkillResolver` only catches cross-vendor dupes, so the engine guards same-vendor dupes upfront to prevent silent first-wins behavior.

## 0.5 → 0.6

0.6.0 retires boost-core's Composer plugin. boost-core is now a plain `library` — it runs no install-time code, so there is no `allow-plugins` trust prompt and no install-time execution surface. Three things change for consumers.

### `composer boost:*` commands are gone — use `vendor/bin/boost`

The plugin registered `composer boost:install`, `composer boost:sync`, etc. as Composer subcommands. With the plugin removed, every command runs through the standalone binary, with the `boost:` prefix dropped:

| Was | Now |
|---|---|
| `composer boost:install` | `vendor/bin/boost install` |
| `composer boost:sync` | `vendor/bin/boost sync` |
| `composer boost:scan` | `vendor/bin/boost scan` |
| `composer boost:doctor` | `vendor/bin/boost doctor` |
| `composer boost:tags` | `vendor/bin/boost tags` |
| `composer boost:new` | `vendor/bin/boost new` |

Update any scripts, CI steps, or docs that invoked `composer boost:*`.

### Auto-sync no longer happens automatically

The plugin auto-ran `boost sync` on every `composer install` / `composer update` (the `post-autoload-dump` hook). That hook is gone. To keep a `composer install` re-syncing, wire the script callback into your **own root `composer.json`**:

```json
"scripts": {
    "post-install-cmd": ["SanderMuller\\BoostCore\\Scripts\\BoostAutoSync::run"],
    "post-update-cmd":  ["SanderMuller\\BoostCore\\Scripts\\BoostAutoSync::run"]
}
```

A dependency's own `post-install-cmd` does not fire in a consuming project — only the root package's scripts run — so this must go in your project's `composer.json`. Otherwise, run `vendor/bin/boost sync` yourself (e.g. in CI). `BOOST_SKIP_AUTOSYNC=1` still disables the callback.

### Globally-installed skill packages: `boost sync --scope=user --all`

The plugin also auto-synced skills for `composer global require`-d packages. That is replaced by an explicit command — after a global install, run once:

```bash
vendor/bin/boost sync --scope=user --all
```

It user-scope-syncs every globally-installed package that ships `resources/boost/skills/`. Tag filters and the vendor allowlist are project-scope controls; with no `boost.php` in user scope, neither applies. (Since 1.13 you can pick skills per package in `~/.boost/user-scope.php` — see 1.12 → 1.13.)

### Drop the now-dead `allow-plugins` entry

A consumer `composer.json` that listed `sandermuller/boost-core` under `config.allow-plugins` can remove that entry — boost-core is no longer a plugin. Leaving it is harmless (Composer ignores an `allow-plugins` entry for a non-plugin), so the cleanup is optional.

## 0.3 → 0.4

### User-scope skill paths now vendor-namespaced

Pre-0.4, user-scope skills landed at `~/.{agent}/skills/<package-basename>/...` — so `acme/repo-init` and `vendor-b/repo-init` would collide on `~/.{agent}/skills/repo-init/`. The 0.3 line shipped graceful warn-and-skip behaviour for collisions; 0.4 fixes the underlying cause by namespacing paths by the full `vendor/package` slug. The `/` is replaced with `__` (double underscore) — a sequence that the Composer name spec forbids inside vendor or project parts, which makes the slug mapping injective (no two distinct package names can produce the same slug).

| Was (0.3) | Now (0.4) |
|---|---|
| `~/.{agent}/skills/repo-init/...` (from `acme/repo-init`) | `~/.{agent}/skills/acme__repo-init/...` |
| `~/.{agent}/skills/repo-init/...` (from `vendor-b/repo-init` — would have warn-and-skip-collided in 0.3) | `~/.{agent}/skills/vendor-b__repo-init/...` (now coexists) |

**Migration steps:** none required by hand for the common case. The first `syncUser()` invocation against each installed package after the 0.4 bump runs a one-time auto-migration:

1. Detects `~/.{agent}/skills/<old-basename>/` for the package being synced
2. Verifies the legacy dir's contents are reproducible from THIS package's `resources/boost/skills/` tree (ownership check)
3. If the new `~/.{agent}/skills/<vendor>__<basename>/` dir does NOT already exist, renames
4. Idempotent: subsequent syncs find no old dir and no-op
5. Safe: if both old and new dirs exist (manually-created new dir, partial migration), skips the rename rather than clobbering

The migration is per-package and triggers naturally as each `composer global require`'d package's plugin / manual `composer boost:sync --scope=user` invocation happens. Packages uninstalled before their migration would have run leave their old basename dirs behind — same as the existing "stale-skills-on-`composer global remove`" known limitation.

**Pre-0.2 collision states require manual cleanup.** The collision-detection guard in `BoostCorePlugin::runGlobalSync` shipped in 0.2.0; pre-0.2, two installed packages with the same basename both wrote to `~/.{agent}/skills/<basename>/`, last-writer wins. Post-0.4, the auto-migration's ownership check refuses to rename such a dir (foreign files mean mis-attribution risk), and the legacy dir is left in place. To resolve: inspect `~/.{agent}/skills/<basename>/`, copy any wanted files to the right `~/.{agent}/skills/<vendor>__<basename>/` dir manually, then `rm -rf ~/.{agent}/skills/<basename>/`.

**For scripts / docs referencing user-scope paths**: update any hard-coded `~/.{agent}/skills/<basename>/` references to `~/.{agent}/skills/<vendor>__<basename>/`. Boost-core's collision-detection code path stays in place defensively but is unreachable for any valid Composer package name.

## 0.2 → 0.3

### `composer boost:init` removed

`boost:install` now handles starter-file generation itself when `boost.php` is missing. The previous two-step flow (`composer boost:init` then `composer boost:install`) collapses into a single `composer boost:install` invocation that:

1. Generates a starter `boost.php` at the project root if none exists.
2. Loads the (now-existing) `boost.php`.
3. Opens the interactive picker for agents + vendor allowlist.
4. Writes the picked choices back via AST modification.

If `boost.php` already exists, step 1 is skipped and the command behaves exactly as it did in 0.2 (interactive picker only).

**Migration steps:**

| Was | Now |
|---|---|
| `composer boost:init && composer boost:install` | `composer boost:install` |
| `composer boost:init --force` | Delete `boost.php` by hand, then `composer boost:install` |
| CI script calling `boost:init` | Replace with `boost:install` (interactive — pin agents/vendors in committed `boost.php` if running in CI) |
| Docs/READMEs mentioning `boost:init` | Replace with `boost:install` and note it auto-generates the starter |

The `BoostConfigNotFoundException` error message now points at `composer boost:install` (was `composer boost:init`); update any error-handling code that grepped the old text.

No data migration is required — `boost.php`'s shape is unchanged.

## 0.1 → 0.2

See the [0.2.0 release notes](https://github.com/sandermuller/boost-core/releases/tag/0.2.0) for the full set of changes (auto-sync in `composer global` context, always-dir-form skill output with automatic legacy-sibling cleanup, `BOOST_SKIP_GITIGNORE=1` env-var escape hatch, `BaseCommandAdapter` plugin fix).

No code-level migration steps are required — the only manual cleanup is for projects that previously had flat `.{agent}/skills/<name>.md` outputs committed to git: those should be removed and replaced with the new `.{agent}/skills/<name>/SKILL.md` shape (the sync prunes them on first run if they're still on disk; only git-tracked copies need a separate `git rm`).
