<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Sync;

use LogicException;
use SanderMuller\BoostCore\Agents\AgentTarget;
use SanderMuller\BoostCore\Agents\AmpTarget;
use SanderMuller\BoostCore\Agents\ClaudeCodeTarget;
use SanderMuller\BoostCore\Agents\CodexTarget;
use SanderMuller\BoostCore\Agents\CopilotTarget;
use SanderMuller\BoostCore\Agents\CursorTarget;
use SanderMuller\BoostCore\Agents\GeminiTarget;
use SanderMuller\BoostCore\Agents\JunieTarget;
use SanderMuller\BoostCore\Agents\KiroTarget;
use SanderMuller\BoostCore\Agents\OpenCodeTarget;
use SanderMuller\BoostCore\Config\AmbiguousBoostConfigException;
use SanderMuller\BoostCore\Config\BoostConfig;
use SanderMuller\BoostCore\Config\BoostConfigLoader;
use SanderMuller\BoostCore\Config\BoostConfigPath;
use SanderMuller\BoostCore\Contracts\SkillRenderer;
use SanderMuller\BoostCore\Conventions\ConventionsPass;
use SanderMuller\BoostCore\Conventions\Diagnostic;
use SanderMuller\BoostCore\Conventions\KeepReason;
use SanderMuller\BoostCore\Conventions\LocalConventionsLoader;
use SanderMuller\BoostCore\Discovery\DiscoveredEmitter;
use SanderMuller\BoostCore\Discovery\DiscoveredVendor;
use SanderMuller\BoostCore\Discovery\EmitterDiscovery;
use SanderMuller\BoostCore\Discovery\VendorScanner;
use SanderMuller\BoostCore\Enums\Agent;
use SanderMuller\BoostCore\Env;
use SanderMuller\BoostCore\Skills\CollidingSkillsException;
use SanderMuller\BoostCore\Skills\CollidingSubagentsException;
use SanderMuller\BoostCore\Skills\Command;
use SanderMuller\BoostCore\Skills\CommandLoader;
use SanderMuller\BoostCore\Skills\CommandSkillNameClash;
use SanderMuller\BoostCore\Skills\DuplicateGuidelineNameException;
use SanderMuller\BoostCore\Skills\DuplicateSubagentNameException;
use SanderMuller\BoostCore\Skills\FrontmatterParser;
use SanderMuller\BoostCore\Skills\Guideline;
use SanderMuller\BoostCore\Skills\GuidelineLoader;
use SanderMuller\BoostCore\Skills\GuidelineResolver;
use SanderMuller\BoostCore\Skills\GuidelineTagFilter;
use SanderMuller\BoostCore\Skills\Remote\CurlHttpTransport;
use SanderMuller\BoostCore\Skills\Remote\GitHubFetcher;
use SanderMuller\BoostCore\Skills\Remote\RemoteOrphanPruner;
use SanderMuller\BoostCore\Skills\Remote\RemoteSkillCache;
use SanderMuller\BoostCore\Skills\Remote\RemoteSkillIngester;
use SanderMuller\BoostCore\Skills\Remote\RemoteSkillSource;
use SanderMuller\BoostCore\Skills\Remote\RemoteSkillSyncCoordinator;
use SanderMuller\BoostCore\Skills\Rendering\SkillRendererDispatcher;
use SanderMuller\BoostCore\Skills\Skill;
use SanderMuller\BoostCore\Skills\SkillDependencyDiagnostics;
use SanderMuller\BoostCore\Skills\SkillDependencyResolver;
use SanderMuller\BoostCore\Skills\SkillLoader;
use SanderMuller\BoostCore\Skills\SkillResolver;
use SanderMuller\BoostCore\Skills\SkillTagFilter;
use SanderMuller\BoostCore\Skills\Subagent;
use SanderMuller\BoostCore\Skills\SubagentDiagnostics;
use SanderMuller\BoostCore\Skills\SubagentLoader;
use SanderMuller\BoostCore\Skills\SubagentPipeline;
use Throwable;

/**
 * Orchestrates a full boost:sync run.
 *
 * Pipeline:
 * 1. Load boost.php config.
 * 2. Snapshot installed Composer packages.
 * 3. Walk vendor publishers, filter by allowlist.
 * 4. Discover FileEmitter classes from allowlisted vendors.
 * 5. Load host + vendor skills/guidelines.
 * 6. Resolve collisions (host wins, vendor-vs-vendor strict unless --force).
 * 7. Run FileEmitters (before fan-out — one-way dependency).
 * 8. Agent fan-out: skills + guidelines per active agent.
 *
 * @internal
 */
final readonly class SyncEngine
{
    /**
     * Retired-paths registry. Paths boost-core has emitted to in past
     * versions but no longer maintains. Adding a path requires conscious
     * decision; the registry is the audit surface for "what cleanup
     * contract does sync enforce."
     *
     * Public so `boost doctor --check-stale-paths` can surface
     * registry-tracked paths read-only without duplicating the list. Sync
     * owns deletion, doctor owns read-only reporting.
     *
     * @var list<string>
     */
    public const RETIRED_COPILOT_PATHS = [
        '.github/copilot-instructions.md', // Copilot reads root AGENTS.md
        '.github/skills',                  // Copilot reads .agents/skills via shared pool
    ];

    private InstalledPackages $installedPackages;

    private SkillLoader $skillLoader;

    private GuidelineLoader $guidelineLoader;

    private CommandLoader $commandLoader;

    private SubagentPipeline $subagentPipeline;

    private VendorScanner $vendorScanner;

    private EmitterDiscovery $emitterDiscovery;

    private RemoteSkillIngester $remoteSkillIngester;

    private RemoteOrphanPruner $remoteOrphanPruner;

    private RemoteSkillSyncCoordinator $remoteCoordinator;

    private InjectedVendorMerger $injectedVendorMerger;

    /**
     * @param  list<AgentTarget>  $agentTargets
     */
    public function __construct(
        private array $agentTargets,
        private BoostConfigLoader $configLoader = new BoostConfigLoader(),
        private FrontmatterParser $frontmatterParser = new FrontmatterParser(),
        private SkillResolver $skillResolver = new SkillResolver(),
        private GuidelineResolver $guidelineResolver = new GuidelineResolver(),
        private FileWriter $writer = new FileWriter(),
        private GitignoreManager $gitignoreManager = new GitignoreManager(),
        private SkillTagFilter $skillTagFilter = new SkillTagFilter(),
        private GuidelineTagFilter $guidelineTagFilter = new GuidelineTagFilter(),
        private FilteredSkillPruner $filteredSkillPruner = new FilteredSkillPruner(),
        ?InstalledPackages $installedPackages = null,
        ?RemoteSkillIngester $remoteSkillIngester = null,
        ?RemoteOrphanPruner $remoteOrphanPruner = null,
        // Explicit config-file override (CLI `--config`). Null → BoostConfigPath
        // auto-discovers root vs .config/boost.php. Used at every config load.
        private ?string $configFile = null,
        private SyncManifestWriter $manifestWriter = new SyncManifestWriter(),
        private StaleFileCleaner $staleFileCleaner = new StaleFileCleaner(),
        private UserScopeManifestWriter $userScopeManifestWriter = new UserScopeManifestWriter(),
        private SkillDependencyResolver $skillDependencyResolver = new SkillDependencyResolver(),
    ) {
        $this->injectedVendorMerger = new InjectedVendorMerger($this->skillTagFilter, $this->guidelineTagFilter);
        $this->installedPackages = $installedPackages ?? InstalledPackages::fromComposer();
        $this->skillLoader = new SkillLoader($this->frontmatterParser);
        $this->guidelineLoader = new GuidelineLoader($this->frontmatterParser);
        $this->commandLoader = new CommandLoader($this->frontmatterParser);
        $this->subagentPipeline = new SubagentPipeline(new SubagentLoader($this->frontmatterParser));
        $this->vendorScanner = new VendorScanner($this->installedPackages);
        $this->emitterDiscovery = new EmitterDiscovery($this->installedPackages);
        $this->remoteSkillIngester = $remoteSkillIngester ?? new RemoteSkillIngester(
            cache: new RemoteSkillCache(
                fetcher: new GitHubFetcher(new CurlHttpTransport()),
            ),
            // Truthy-value check — `BOOST_REMOTE_STRICT=0` / `false` / `off`
            // must KEEP the documented warn-and-skip behavior. A bare presence
            // check would flip strict on for the no-op assignments users
            // reach for when they think they're disabling the flag.
            strict: Env::flagEnabled(Env::REMOTE_STRICT),
        );
        $this->remoteOrphanPruner = $remoteOrphanPruner ?? new RemoteOrphanPruner();
        $this->remoteCoordinator = new RemoteSkillSyncCoordinator(
            ingester: $this->remoteSkillIngester,
            orphanPruner: $this->remoteOrphanPruner,
            skillTagFilter: $this->skillTagFilter,
        );
    }

    public static function default(?InstalledPackages $installedPackages = null, ?string $configFile = null): self
    {
        return new self(
            agentTargets: self::allAgentTargets(),
            installedPackages: $installedPackages,
            configFile: $configFile,
        );
    }

    /**
     * The canonical FULL catalog of every supported agent target. Used both by
     * default() and by the emitter reserved-path denylist — the latter must
     * reserve EVERY agent's emission roots regardless of the instance's fan-out
     * subset: a subset-constructed engine, e.g.
     * `new SyncEngine([new ClaudeCodeTarget()])`, must still reserve
     * `.cursor/…`, `.agents/skills/`, etc. against emitter writes.
     *
     * @return list<AgentTarget>
     */
    public static function allAgentTargets(): array
    {
        return [
            new ClaudeCodeTarget(),
            new CursorTarget(),
            new CopilotTarget(),
            new CodexTarget(),
            new GeminiTarget(),
            new JunieTarget(),
            new KiroTarget(),
            new OpenCodeTarget(),
            new AmpTarget(),
        ];
    }

    /**
     * Sync a globally-installed package's own `resources/boost/skills/` into
     * the user's home directory so the skills activate in every AI session
     * on the machine. Used primarily by Composer-global tools like
     * `sandermuller/repo-init`.
     *
     * Source: `$packageRoot/resources/boost/skills/`.
     * Target: `$HOME/.{agent}/skills/<skill-name>-user/SKILL.md` — flat, so
     * agents discover it, and suffixed, so it never hides a project skill of
     * the same name ({@see UserScopeSkillRenamer}).
     * Guidelines are NOT fanned out wholesale in user scope — an always-on
     * guideline would pollute every session on the machine with
     * project-specific instructions. Only a guideline the AUTHOR marked
     * user-scope eligible is published, into a boost-owned per-package file
     * (`~/.claude/boost/<vendor>__<package>.md`); the operator adds the import
     * line. Boost never writes the operator's own `~/.claude/CLAUDE.md`.
     *
     * No `boost.php` required: the invoking package itself is the source,
     * all 9 agents are activated by default.
     */
    public function syncUser(string $packageRoot, bool $checkOnly = false, ?string $homeRoot = null, UserScopeCheckOverlay $overlay = new UserScopeCheckOverlay()): UserScopeResult
    {
        $packageRoot = rtrim($packageRoot, '/');
        $home = $homeRoot !== null ? rtrim($homeRoot, '/') : self::resolveHomeDirectory();

        $composerJson = $packageRoot . '/composer.json';
        if (! is_file($composerJson)) {
            return new UserScopeResult(
                packageName: '',
                homeRoot: $home,
                writes: [],
                errors: [sprintf('composer.json not found at %s', $composerJson)],
                check: $checkOnly,
            );
        }

        $packageName = $this->extractPackageName($composerJson);
        if ($packageName === null) {
            return new UserScopeResult(
                packageName: '',
                homeRoot: $home,
                writes: [],
                errors: [sprintf('Could not read `name` from %s', $composerJson)],
                check: $checkOnly,
            );
        }

        // The operator's selection. A broken file fails closed: nothing is
        // published and nothing is reaped until the operator fixes it.
        $config = UserScopeConfig::fromHome($home);
        if ($config->hasErrors()) {
            return new UserScopeResult(
                packageName: $packageName,
                homeRoot: $home,
                writes: [],
                errors: $config->errors(),
                check: $checkOnly,
            );
        }

        $skillsDir = $packageRoot . '/resources/boost/skills';

        /** @var list<Skill> $skills */
        $skills = [];
        foreach ($this->skillLoader->load($skillsDir, $packageName, projectRoot: $packageRoot) as $skill) {
            $skills[] = $skill;
        }

        $selected = (new UserScopeSkillSelector())->select($skills, $config->selectionFor($packageName), $packageName, $config->path);

        /** @var list<WrittenFile> $writes */
        $writes = [];
        /** @var list<string> $errors */
        $errors = [];

        // Guidance is PLANNED (read-only) before anything is written. A refused
        // guideline makes the run unclean, and an unclean run skips the manifest
        // update — so writing skills first would leave new files untracked and
        // updated files recorded under a stale sha, beyond the reach of a later
        // reap. Nothing is published at all instead, and the whole prior state
        // stays consistent with the manifest that still describes it.
        $guidancePlanner = new UserScopeGuidancePlanner($this->guidelineLoader);
        $guidancePlan = $guidancePlanner->plan($packageRoot, $packageName, $this->agentTargets, $errors);
        if ($errors !== []) {
            return new UserScopeResult(
                packageName: $packageName,
                homeRoot: $home,
                writes: $writes,
                errors: $errors,
                check: $checkOnly,
            );
        }

        $renamed = (new UserScopeSkillRenamer())->rename($selected['skills']);
        $warnings = [...$selected['warnings'], ...$renamed['warnings']];

        $priorManifest = UserScopeManifest::fromFile(UserScopeManifest::pathFor($home, $packageName));
        // A path an earlier `--check` step would delete is no longer its old
        // owner's claim: that owner's rewritten manifest would drop it.
        $foreignPaths = [
            ...array_diff_key(
                UserScopeManifest::pathsRecordedByOthers($home, self::packageSuffix($packageName), $overlay->ignoredSlugs),
                $overlay->absent,
            ),
            ...$overlay->claimed,
        ];

        // Plan every agent's writes first: the collision guard must see the
        // whole plan before anything is written (see UserScopeCollisionGuard).
        /** @var list<array{target: AgentTarget, pending: PendingWrite}> $planned */
        $planned = [];
        foreach ($this->agentTargets as $target) {
            foreach ($target->plan($renamed['skills'], []) as $pending) {
                $planned[] = ['target' => $target, 'pending' => $pending];
            }
        }

        $errors = (new UserScopeCollisionGuard())->check(
            $home,
            $packageName,
            array_column($planned, 'pending'),
            $priorManifest,
            $foreignPaths,
            $overlay->absent,
        );
        if ($errors !== []) {
            return new UserScopeResult(
                packageName: $packageName,
                homeRoot: $home,
                writes: $writes,
                errors: $errors,
                check: $checkOnly,
                warnings: $warnings,
            );
        }

        // Every user-scope path this package emits this sync — the keep set the
        // clean-slate reap diffs against, and the new manifest's contents.
        /** @var array<string, true> $emittedPaths */
        $emittedPaths = [];
        foreach ($planned as ['target' => $target, 'pending' => $pending]) {
            $emittedPaths[$pending->relativePath] = true;

            // No legacy-sibling prune at user scope: no boost release ever wrote a
            // flat `<name>-user.md`, so a file there belongs to someone else.
            $this->writeAndPrune($home, new PendingWrite($pending->relativePath, $pending->content), $target, $checkOnly, $writes, $errors);
        }

        // User-scope guidelines: only the author-eligible subset, one
        // boost-owned file per package per agent that supports the mechanism.
        $guidanceEmitted = $guidancePlanner->emit(
            $this->writer,
            $home,
            $guidancePlan['writes'],
            $checkOnly,
            $writes,
            $errors,
        );
        $emittedPaths = [...$emittedPaths, ...$guidanceEmitted];

        // Boost never edits `~/.claude/CLAUDE.md`, so say which import line the
        // published guidance file needs (read-only; silent under --check).
        $warnings = [...$warnings, ...UserScopeGuidanceImportHint::forRun($home, self::packageSuffix($packageName), $writes, $checkOnly)];

        // Ownership reconcile (0.19.0): the user-scope counterpart of the project
        // reap. Gated on a CLEAN run — a write error makes a still-needed path
        // look "absent this run", so reaping or rewriting the manifest over a
        // transient failure could delete a live file. On failure the prior
        // manifest stays last-known-good for the next clean run.
        if ($errors === []) {
            // Validate delete candidates against the FULL agent catalog so a
            // dropped skill's copies are reapable under every agent — including
            // ones this (possibly narrowed) engine does not drive.
            $slugRoots = self::userScopeSlugRootsForSlug(self::packageSuffix($packageName));

            // The keep set is keyed by SKILL, not by exact emitted path: take each
            // path the active targets emit, reduce it to its per-skill suffix
            // (`<skillName>-user/<file>`, identical across agents), and re-expand across
            // every agent root. A still-shipped skill is then kept on EVERY agent
            // (so a narrowed engine never over-deletes an inactive agent's live
            // copy), while a dropped skill is kept on NONE (so its stale copies
            // are reaped under every agent, active or not) — resolving both codex
            // 0.19.0 findings at once.
            $keep = $this->userScopeKeepAcrossAgents($emittedPaths);

            // A guidance file lives outside `<skillsDir>/<slug>/`, so the
            // skill-keyed keep set never covers it. The planner's keep set spans
            // the full agent catalog and is keyed on ELIGIBILITY, not on this
            // run's emissions, so a narrowed engine never reaps an inactive
            // agent's live guidance — while a package that drops its last
            // eligible guideline keeps nothing and the stale file is reaped.
            $keep = [...$keep, ...$guidancePlan['keep']];

            // Clean-slate: reap prior-recorded paths whose skill this package no
            // longer emits (a dropped/renamed skill), sha-gated + slug-validated.
            // The next sync re-reaps any retain-on-fail leftover, so no retain
            // bookkeeping here.
            $cleanSlate = (new UserScopeReaper())->reap($home, $slugRoots, $priorManifest, $keep, $checkOnly, $foreignPaths);
            foreach ($cleanSlate['writes'] as $reaped) {
                $writes[] = $reaped;
            }

            if (! $checkOnly) {
                $writeError = $this->userScopeManifestWriter->write($home, $packageName, $packageRoot, $emittedPaths, $priorManifest);
                if ($writeError !== null) {
                    $errors[] = $writeError;
                }
            }
        }

        return new UserScopeResult(
            packageName: $packageName,
            homeRoot: $home,
            writes: $writes,
            errors: $errors,
            check: $checkOnly,
            warnings: $warnings,
        );
    }

    /**
     * The clean-slate reaper's keep set, keyed by SKILL rather than exact path —
     * the heavy expansion lives in {@see UserScopeReaper::keepAcrossAgents}; this
     * only gathers the active vs full slug roots it diffs against.
     *
     * @param  array<string, true>  $emittedPaths  active-target emissions this sync
     * @return array<string, true>  full-path keep set spanning every agent root
     */
    private function userScopeKeepAcrossAgents(array $emittedPaths): array
    {
        $activeRoots = [];
        foreach ($this->agentTargets as $target) {
            $activeRoots[] = $target->skillsDirectoryRelative();
        }

        return UserScopeReaper::keepAcrossAgents($emittedPaths, array_values(array_unique($activeRoots)), self::userScopeSkillsDirs());
    }

    /**
     * Every agent's skills directory across the FULL static catalog — the roots
     * flat user-scope skill dirs (`<skillsDir>/<name>-user/`) live under.
     *
     * @return list<string>
     */
    public static function userScopeSkillsDirs(): array
    {
        $dirs = [];
        foreach (self::allAgentTargets() as $target) {
            $dirs[] = $target->skillsDirectoryRelative();
        }

        return array_values(array_unique($dirs));
    }

    /**
     * Legacy nested slug roots (`<skillsDir>/<vendor__pkg>`, the pre-flat
     * user-scope layout) plus the package's guidance-file paths, from a bare
     * slug across the FULL static agent catalog. The flat `<name>-user/` skill
     * paths are validated by {@see UserScopeReaper::isFlatSkillPath()} instead;
     * the legacy roots stay so the first flat sync reaps the old nested copies.
     * Used by reconcile-on-REMOVE, which keys off the manifest filename
     * stem rather than a live package name, and must reap every agent's copy of a
     * package that is gone (a removed/dropped package may have written for agents
     * not active in the reconciling run).
     *
     * @return list<string>
     */
    public static function userScopeSlugRootsForSlug(string $slug): array
    {
        $roots = [];
        foreach (self::allAgentTargets() as $target) {
            $roots[] = $target->skillsDirectoryRelative() . '/' . $slug;
        }

        // The per-package user-scope guidance files are exact-path roots:
        // without them the reaper's slug-prefix predicate would refuse to delete
        // a stale guidance file, and reconcile-on-remove would leave a removed
        // package's guidance in every session forever.
        $roots = [...$roots, ...UserScopeGuidancePlanner::guidancePathsForSlug($slug)];

        return array_values(array_unique($roots));
    }

    /**
     * User-scope sync EVERY installed package that ships
     * `resources/boost/skills/`. Surfaced as `boost sync --scope=user
     * --all`, run once after a `composer global require`.
     *
     * The per-package loop lives in {@see UserScopeBulkSync} — extracted
     * so it does not load this class's cognitive-complexity budget.
     *
     * @return list<UserScopeResult>  one per skill-shipping package
     */
    public function syncUserAll(bool $checkOnly = false, ?string $homeRoot = null): array
    {
        return (new UserScopeBulkSync())->run($this, $this->vendorScanner, $checkOnly, $homeRoot);
    }

    public static function resolveHomeDirectory(): string
    {
        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            return rtrim($home, '/');
        }

        // Windows fallback
        $userprofile = getenv('USERPROFILE');
        if (is_string($userprofile) && $userprofile !== '') {
            return rtrim($userprofile, '/\\');
        }

        return sys_get_temp_dir();
    }

    private function extractPackageName(string $composerJsonPath): ?string
    {
        $raw = @file_get_contents($composerJsonPath);
        $decoded = $raw === false ? null : json_decode($raw, true);
        $name = is_array($decoded) ? ($decoded['name'] ?? null) : null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Vendor-namespaced slug used as the user-scope path segment under
     * `~/.{agent}/skills/<suffix>/`.
     *
     * `acme/foo` → `acme__foo`. Names without a `/` (rare; non-Composer
     * packages) pass through unchanged.
     *
     * Separator choice: `__` (double underscore) is disallowed by the
     * Composer name spec — both vendor and project parts only permit a
     * single `_` between alphanumerics. So `__` cannot appear inside a
     * valid Composer name, which makes this mapping injective: distinct
     * package names always produce distinct slugs (no `vendor-a/foo` vs
     * `vendor/a-foo` style ambiguity that a `-` separator would admit).
     */
    public static function packageSuffix(string $packageName): string
    {
        return str_replace('/', '__', $packageName);
    }

    /**
     * Resolve the same skill / guideline / command set `sync()` would
     * emit, without writing anything. Powers `boost where` (origin
     * tracing) — same pipeline as the live sync (host + scanned vendors
     * + remote, tag-filtered, collision-resolved), exposed as a
     * read-only inspection.
     *
     * Each resolved item carries a `sourceVendor` field (or null for
     * host). The key lists let the caller label each origin precisely
     * PER CATEGORY — a vendor publishing only guidelines must not show
     * up as a `vendor` source for the SKILLS section, and the remote-
     * skills pipeline is skills-only so guidelines/commands never get
     * the `remote` label:
     *
     *  - `remoteSourceKeys` — `<owner>/<repo>` keys from `withRemoteSkills(...)`.
     *    SKILLS-only — there is no remote-guideline or remote-command pipeline.
     *  - `scannedSkillVendorKeys` — allowlisted vendors that publish skills.
     *  - `scannedGuidelineVendorKeys` — allowlisted vendors that publish guidelines.
     *
     * Overlap is legal (a `<vendor>/<package>` key can participate in
     * both `withRemoteSkills` and the scanned-vendor skill set as long
     * as skill names stay unique upstream). `WhereCommand` consumes
     * the per-category sets to render unambiguous labels.
     *
     * Caller-injected vendors (the wrapper-package pattern) are NOT
     * included — those are runtime-only inputs to `sync()` and the
     * wrapper owns its own inspection surface.
     *
     * @return array{skills: list<Skill>, subagents: list<Subagent>, subagentShadows: list<array{subagent: string, shadowedVendor: string}>, subagentWarnings: list<string>, subagentDependencyWarnings: list<array{name: string, dependents: list<string>, reason: 'excluded'|'missing'}>, guidelines: list<Guideline>, commands: list<Command>, remoteSourceKeys: list<string>, scannedSkillVendorKeys: list<string>, scannedGuidelineVendorKeys: list<string>, skillDependencyWarnings: list<array{name: string, dependents: list<string>, reason: 'excluded'|'missing'}>, skillMalformedRequires: list<string>}  The two skill-dependency keys mirror `resolveSkills()` so `boost validate` / `boost doctor` report the exact demand outcome a sync would produce.
     */
    public function resolveForInspection(string $projectRoot): array
    {
        $projectRoot = rtrim($projectRoot, '/');
        $config = $this->configLoader->load($projectRoot, $this->configFile);
        $allowedVendors = $this->discoverAllowedVendors($config);

        $remoteSourceKeys = array_map(
            static fn (RemoteSkillSource $source): string => $source->source,
            $config->remoteSkills,
        );

        $scannedSkillVendorKeys = [];
        $scannedGuidelineVendorKeys = [];
        foreach ($allowedVendors as $vendor) {
            if ($vendor->publishesSkills()) {
                $scannedSkillVendorKeys[] = $vendor->name;
            }

            if ($vendor->guidelinesPath !== null) {
                $scannedGuidelineVendorKeys[] = $vendor->name;
            }
        }

        $renderErrors = [];
        $skillResolution = $this->resolveSkills($projectRoot, $config, $allowedVendors, false, [], true);

        // Shipped skills drive rescue, so inspection must pass them or `boost
        // doctor` reports a different outcome than a sync would produce.
        $subagents = $this->subagentPipeline->resolve($config, $allowedVendors, false, $skillResolution['skills']);

        return [
            'skills' => $skillResolution['skills'],
            'subagents' => $subagents->subagents,
            'subagentShadows' => $subagents->shadows,
            'subagentWarnings' => $subagents->loadWarnings,
            'subagentDependencyWarnings' => $subagents->dependencyWarnings,
            'guidelines' => $this->resolveGuidelines($projectRoot, $config, $allowedVendors, false, [], $renderErrors),
            'commands' => $this->resolveCommands($config),
            'remoteSourceKeys' => array_values($remoteSourceKeys),
            'scannedSkillVendorKeys' => $scannedSkillVendorKeys,
            'scannedGuidelineVendorKeys' => $scannedGuidelineVendorKeys,
            'skillDependencyWarnings' => $skillResolution['dependencyWarnings'],
            'skillMalformedRequires' => $skillResolution['malformedRequires'],
        ];
    }

    /**
     * Back-compat thin wrapper around `resolveForInspection()`. New callers
     * should use the broader method directly.
     *
     * Preserves the `scannedVendorKeys` shape — the union of every
     * allowlisted vendor that publishes anything, regardless of category.
     *
     * @return array{skills: list<Skill>, remoteSourceKeys: list<string>, scannedVendorKeys: list<string>}
     */
    public function resolveSkillsForInspection(string $projectRoot): array
    {
        $full = $this->resolveForInspection($projectRoot);

        $scannedUnion = array_values(array_unique([
            ...$full['scannedSkillVendorKeys'],
            ...$full['scannedGuidelineVendorKeys'],
        ]));

        return [
            'skills' => $full['skills'],
            'remoteSourceKeys' => $full['remoteSourceKeys'],
            'scannedVendorKeys' => $scannedUnion,
        ];
    }

    /**
     * @param  array<string, list<Skill>>  $injectedVendorSkills  Pre-built Skills keyed by source vendor (e.g. `['laravel/boost' => $skills]`). Caller-controlled injection point — covers ecosystems whose layout boost-core's VendorScanner does not match (laravel/boost's `.ai/<pkg>/`, ad-hoc bridges). Tag filter applies the same as for scanned vendors.
     * @param  list<SkillRenderer>  $extraSkillRenderers  Additional renderers to append to `BoostConfig::skillRenderers` for this sync transaction. Caller-controlled — lets a wrapper package (e.g. project-boost-laravel) guarantee its BladeRenderer is registered without forcing users to wire it in `boost.php`. Conflict detection runs against the merged list.
     * @param  array<string, list<Guideline>>  $injectedVendorGuidelines  Pre-built Guidelines keyed by source vendor. Mirrors `$injectedVendorSkills` for the guideline pipeline.
     */
    public function sync(string $projectRoot, bool $checkOnly = false, bool $force = false, array $injectedVendorSkills = [], array $extraSkillRenderers = [], array $injectedVendorGuidelines = []): SyncResult
    {
        $projectRoot = rtrim($projectRoot, '/');
        $config = $this->configLoader->load($projectRoot, $this->configFile);

        // Where the runtime manifest lives: `.config/boost/` when `boost.php` is
        // under `.config/` (so all boost artifacts group there), else root
        // `.boost/`. Resolution mirrors the loader (which already resolved + loaded
        // the same path), so it can't be ambiguous here; default to root defensively.
        try {
            $resolvedConfigPath = BoostConfigPath::resolve($projectRoot, $this->configFile);
            $inConfigDir = $resolvedConfigPath->inConfigDir;
            $configPath = $resolvedConfigPath->path;
        } catch (AmbiguousBoostConfigException) {
            $inConfigDir = false;
            $configPath = $projectRoot . '/' . BoostConfigPath::ROOT;
        }

        $config = $this->injectedVendorMerger->mergeExtraRenderers($config, $extraSkillRenderers);

        $allowedVendors = $this->discoverAllowedVendors($config);

        /** @var list<string> $guidelineRenderErrors */
        $guidelineRenderErrors = [];
        /** @var list<array{guideline: string, shadowedVendor: string}> $hostGuidelineShadows */
        $hostGuidelineShadows = [];
        // Files in a source dir whose extension no registered renderer claims
        // (e.g. a host .blade.php with no BladeRenderer). Skipped by the loaders,
        // surfaced as advisory warnings — never fail the sync or block writes.
        /** @var list<string> $skipWarnings */
        $skipWarnings = [];
        try {
            $skillResolution = $this->resolveSkills($projectRoot, $config, $allowedVendors, $force, $injectedVendorSkills, $checkOnly, $skipWarnings);
            $resolvedGuidelines = $this->resolveGuidelines($projectRoot, $config, $allowedVendors, $force, $injectedVendorGuidelines, $guidelineRenderErrors, $hostGuidelineShadows, $skipWarnings);
            // Vendor-vs-vendor subagent collisions ride the same catch: both are
            // "two packages publish one name", both are fatal, and both are
            // resolved the same way (host override, or `--force`).
            $subagents = $this->subagentPipeline->resolve($config, $allowedVendors, $force, $skillResolution['skills']);
        } catch (CollidingSkillsException|CollidingSubagentsException|DuplicateSubagentNameException|DuplicateGuidelineNameException $collidingSkillsException) {
            return new SyncResult(writes: [], emitters: [], errors: [$collidingSkillsException->getMessage()], check: $checkOnly);
        } catch (SkillSourceCollisionException $sourceCollisionException) {
            // Caller-config-error class (injected vendor map / remote source
            // overlapping a vendor key). Converted to a SyncResult error so
            // wrappers (BoostAutoSync, project-boost-laravel) that expect
            // sync() to never throw on user-config issues keep working.
            return new SyncResult(writes: [], emitters: [], errors: [$sourceCollisionException->getMessage()], check: $checkOnly);
        }

        $resolvedSkills = $skillResolution['skills'];
        $droppedSkillNames = $skillResolution['droppedNames'];
        $tagFilteredCount = $skillResolution['tagFilteredCount'];
        $remoteErrors = array_merge($skillResolution['remoteErrors'], $guidelineRenderErrors);
        $resolvedCommands = $this->resolveCommands($config);

        // Conventions inlining: build the slot inliner once + inline resolved
        // skills (vendor AND host) before fan-out. Each skill's body gets its
        // `<!--boost:conv …-->` tokens resolved to inlined values, plus the
        // per-skill self-check, owned by ConventionsPass.
        // $conventionsRequiresRuntime aggregates whether ANY live skill still
        // needs the rendered `## Project Conventions` block (a legacy `$.slot`
        // ref or an unresolved/errored token); $conventionsErrors are
        // render-class token errors (fail --check, keep the block).
        $gitignoreManaged = $config->manageGitignore && getenv(Env::SKIP_GITIGNORE) === false;
        $conventionsPass = ConventionsPass::build($this->installedPackages, $config, (new LocalConventionsLoader())->loadFor($configPath, $gitignoreManaged));
        $skillInline = $conventionsPass->inlineSkills($resolvedSkills);
        $resolvedSkills = $skillInline['skills'];
        $subagentInline = $conventionsPass->inlineSubagents(SubagentPipeline::emittable($this->agentTargets, $config, $subagents->subagents));
        /** @var list<Diagnostic> $conventionsDiagnostics */
        $conventionsDiagnostics = [...$conventionsPass->diagnostics(), ...$skillInline['selfCheck'], ...$subagentInline['selfCheck']];
        /** @var list<string> $conventionsErrors */
        $conventionsErrors = [...$skillInline['errors'], ...$subagentInline['errors']];
        $conventionsRequiresRuntime = $skillInline['requiresRuntime'];
        $conventionsInlinedAny = $skillInline['inlinedAny'];

        $context = new SyncContext(
            projectRoot: $projectRoot,
            packages: $this->installedPackages,
            config: $config,
        );

        // Build the stale-OTHER-layout-manifest advisory (a prior root↔.config
        // migration) NOW, BEFORE writeSyncManifest prunes it — so it reports
        // identically under `--check` (file still present) and a real sync (already
        // pruned by the time diagnostics are assembled). Late capture would make
        // check report it and real not: a check≠real divergence.
        $staleManifestDiagnostics = $this->manifestWriter->staleManifestDiagnostics($projectRoot, $inConfigDir, $gitignoreManaged);

        // Load the PRIOR ownership manifest (state at sync start). All
        // destructive decisions (empty-guard clear, orphan reap) read this
        // prior snapshot; the NEW manifest is written only after a successful
        // sync. Absent/corrupt → empty → no ownership asserted.
        //
        // Gated on gitignore management: when it's disabled the manifest is no
        // longer UPDATED (see the write gate below), so reading a now-stale one
        // could blank/reap a file on ownership data that no longer tracks
        // reality. Disabling the READ too degrades ownership-based actions
        // cleanly to the markerless preserve behavior in that mode.
        //
        // Read BEFORE runEmitters: the emitter first-adoption warn consults it
        // to detect taking over a not-yet-owned file.
        $priorManifest = $gitignoreManaged
            ? SyncManifest::fromProjectRoot($projectRoot, $inConfigDir)
            : SyncManifest::empty();

        // Discover wrapper-claimed paths up-front — fed to the managed
        // gitignore block, the stale-cleanup exclusion, the manifest writer, and
        // the emitter reserved-path denylist so an emitter can't claim a
        // wrapper-owned path.
        $activeAgents = array_map(static fn (Agent $agent): string => $agent->value, $config->agents);
        $wrapperEmits = (new WrapperEmitDiscovery($this->installedPackages))->discover($projectRoot, $activeAgents);

        // An emitter must never write to a path boost-core or the operator owns
        // (arbitrary emitter paths could overwrite then later reap operator/core
        // files). Build the denylist before runEmitters.
        $reservedEmitterPaths = $this->reservedEmitterPaths(array_keys($wrapperEmits['paths']));

        /** @var list<Diagnostic> $emitterDiagnostics */
        $emitterDiagnostics = [];
        /** @var array<string, true> $ownableEmitterPaths */
        $ownableEmitterPaths = [];
        $emitterResults = $this->runEmitters(
            $projectRoot,
            $config,
            $context,
            $checkOnly,
            $priorManifest,
            $reservedEmitterPaths,
            $emitterDiagnostics,
            $ownableEmitterPaths,
        );

        // Derive the reap sets once — paths emitted this sync (kept),
        // FQCNs DISABLED/errored this sync (their files preserved), and whether
        // any live emitter output exists (a manifest entry → needs `.boost/`
        // gitignored even in an emitter-only project).
        [
            'intended' => $intendedEmitterPaths,
            'preserved' => $preservedEmitterFqcns,
            'hasLiveOutput' => $hasLiveEmitterOutput,
        ] = OrphanReaper::emitterReapSets($emitterResults);

        [$fanOutWrites, $fanOutErrors, $fanOutCommandWarnings] = $this->fanOut(
            $projectRoot,
            $config,
            $resolvedSkills,
            $resolvedGuidelines,
            $resolvedCommands,
            $subagentInline['subagents'],
            $droppedSkillNames,
            $checkOnly,
            $guidelineRenderErrors,
        );

        $remoteOrphanWrites = $this->remoteCoordinator->applyOrphanPruning(
            $projectRoot,
            $this->agentTargets,
            $config,
            $resolvedSkills,
            $checkOnly,
            $inConfigDir,
        );

        // Snapshot prior boost-managed gitignore patterns BEFORE updateGitignore
        // overwrites them. cleanupStalePaths uses this manifest to distinguish
        // boost-emitted dirs (safe to delete) from operator-authored content.
        $priorManagedPatterns = $this->readPriorGitignorePatterns($projectRoot);
        $priorManagedFiles = $this->staleFileCleaner->enumerateManagedFiles($projectRoot, $priorManagedPatterns);

        // Will this sync write a `.boost/manifest.json`? (Manifest is non-empty
        // when boost emits guidance/skills/commands, or there's a prior to
        // refresh.) If so, `.boost/` must be in the managed .gitignore so the
        // regenerable manifest never dirties the working tree. Computed here —
        // guidance + skills are already resolved — and passed to updateGitignore
        // so the ignore lands in the SAME write, gated to avoid adding `.boost/`
        // to an otherwise-empty project's gitignore. conventions is included
        // because it renders into AGENTS.md (→ a manifest entry) even without
        // host guidelines. An unignored manifest breaks clean-tree / CI checks.
        // Skills/guidelines/commands only EMIT (→ manifest entries) when there
        // are active agents to receive them; with no agents nothing is written
        // regardless of what resolved. Conventions render into AGENTS.md even
        // without the Claude agent, so they count on their own. A prior manifest
        // is refreshed regardless. A live FileEmitter output is also a manifest
        // entry ($hasLiveEmitterOutput, derived above), so it must trigger the
        // `.boost/` gitignore line on its own — an emitter-only project (no
        // agents/conventions) still needs the manifest ignored.
        $willWriteManifest = $gitignoreManaged && (
            ($config->agents !== [] && ($resolvedSkills !== [] || $resolvedGuidelines !== [] || $resolvedCommands !== [] || $subagents->subagents !== []))
            || $config->conventions !== []
            || $hasLiveEmitterOutput
            || ! $priorManifest->isEmpty()
        );

        $gitignoreWrite = $gitignoreManaged
            ? $this->updateGitignore($projectRoot, $config, $checkOnly, array_keys($wrapperEmits['paths']), $willWriteManifest, $inConfigDir, LocalConventionsLoader::ignorePattern($projectRoot, $configPath))
            : null;

        $writes = array_merge($fanOutWrites, $remoteOrphanWrites);
        if ($gitignoreWrite instanceof WrittenFile) {
            $writes[] = $gitignoreWrite;
        }

        // Agent-guidance files (CLAUDE.md/AGENTS.md/GEMINI.md) are written
        // wholesale + markerless here.
        $guidanceResult = (new GuidanceWriter($this->writer, $this->agentTargets))->write(
            $projectRoot,
            $config,
            $resolvedGuidelines,
            $checkOnly,
            $guidelineRenderErrors !== [],
            $priorManifest,
            $conventionsPass,
            $conventionsRequiresRuntime,
            $conventionsInlinedAny,
            $skillInline['keepReasons'],
        );
        $writes = [...$writes, ...$guidanceResult['writes']];
        // Token errors (render-class) from skills + guidance fail --check and
        // were already kept-the-block by the gate; surface them as errors.
        $conventionsErrors = [...$conventionsErrors, ...$guidanceResult['conventionsErrors']];

        $cleanupResult = $this->staleFileCleaner->cleanupStalePaths($projectRoot, $config, $checkOnly, self::RETIRED_COPILOT_PATHS);
        $writes = [...$writes, ...$cleanupResult['writes']];

        // Generic stale-file cleanup — clean-slate model. Any file that
        // was inside a boost-managed gitignore pattern BEFORE this sync but
        // wasn't rewritten by this sync is stale. Delete it. Catches any
        // emission boost-core stopped making (vendor drops a skill, allowlist
        // changes, target emission location moves, etc.) without per-case
        // cleanup logic. Guideline files (CLAUDE.md/AGENTS.md/GEMINI.md) are
        // NOT in the gitignore manifest — they use ManagedRegion + are
        // operator-tracked, so this pass leaves them alone.
        //
        // Error-state safety: skip the clean-slate pass when any error
        // surfaced (fanOut, remote, or emitter). Errors signal partial
        // sync state — a still-declared remote skill that failed to fetch
        // this run is in priorManagedFiles but NOT in $writes; deleting it
        // would discard the previously-cached working copy, breaking the
        // "transient fetch failure preserves prior content" contract.
        // Conventions token errors (render-class) put the sync in a degraded
        // state — skip destructive cleanup/reap/manifest just like other errors.
        $hasAnyError = $fanOutErrors !== [] || $remoteErrors !== [] || $conventionsErrors !== [];
        foreach ($emitterResults as $emitterResult) {
            if ($emitterResult->action === EmitterAction::ERRORED) {
                $hasAnyError = true;

                break;
            }
        }

        /** @var list<Diagnostic> $reapDiagnostics */
        $reapDiagnostics = [];

        // Drift-comparison wrapper-injection awareness: when a wrapper
        // package (e.g., project-boost-laravel) injects skills/guidelines via
        // `injectedVendorSkills`/`injectedVendorGuidelines`, bare-CLI sync
        // would otherwise flag previously-emitted-from-injection files as
        // stale-to-delete because the resolve pass returns empty. The wrapper
        // declares its emit surface via a `BoostWrapper` class implementing
        // `BoostWrapperContract`; the discovery returns the union of those
        // declarations across all installed wrappers, and the cleanup pass
        // excludes those paths from stale-file classification.
        // ($wrapperEmits already computed above to feed the gitignore pass.)
        /** @var list<Diagnostic> $preservedForeignDiagnostics */
        $preservedForeignDiagnostics = [];
        if (! $hasAnyError) {
            // Guidance files boost EMITTED this sync (configured agents +
            // conventions-CLAUDE.md) are managed wholesale by GuidanceWriter, NEVER
            // by this gitignore-pattern stale cleanup — the cleaner exempts exactly
            // that emitted set so a PRIOR managed block from the pre-0.12
            // gitignored-guidance era can't reap an UNCHANGED guidance file (absent
            // from $writes) on the first post-migration sync. The exemption is
            // scoped to the EMITTED set (not all known agents) so a DROPPED agent's
            // stale guidance is still reaped rather than lingering forever.
            //
            // The prior manifest gates the pass: a path under a boost-managed
            // directory that boost never recorded as its own output belongs to
            // another writer and is PRESERVED (reported below), not reaped.
            $stale = $this->staleFileCleaner->cleanupStaleManagedFiles(
                $projectRoot,
                $priorManagedFiles,
                $writes,
                $checkOnly,
                $wrapperEmits['paths'],
                $guidanceResult['emittedGuidancePaths'],
                $priorManifest,
                $priorManagedPatterns,
                $inConfigDir,
            );
            $writes = $stale['writes'];
            $preservedForeignDiagnostics = $stale['diagnostics'];
        }

        // Write the NEW ownership manifest LAST — only on a successful,
        // real (non-check) sync, AFTER all non-destructive writes + cleanup
        // succeeded. Never rewrite from a partial/failed sync, so the prior
        // manifest stays last-known-good. Gated on gitignore management:
        // without it nothing adds `.boost/` to the ignore list, so writing the
        // manifest would leave an untracked file behind and break
        // clean-working-tree / CI flows. When gitignore is unmanaged the
        // manifest simply isn't written → ownership features degrade to the
        // markerless preserve behavior (backward-safe).
        //
        // Also skip on a guideline render failure: writeGuidanceFiles() then
        // preserves the existing guidance files + returns no ownedGuidancePaths,
        // so rewriting the manifest would DROP guidance ownership and a later
        // empty sync could no longer converge previously-owned files. Leaving
        // the prior manifest untouched keeps it last-known-good.
        // Runs in BOTH check and real mode: the orphan reap must be PREVIEWED
        // under `--check` (WOULD_DELETE) so `sync --check` predicts the deletes a
        // real sync performs — check==real parity. Only the manifest WRITE below
        // is gated real-only (persisted ownership state is never written on a
        // check run).
        if (! $hasAnyError && $gitignoreManaged && $guidelineRenderErrors === []) {
            // Reconcile-on-sync orphan reap — delete (or, under --check, preview)
            // boost-owned files recorded in the PRIOR manifest that this sync no
            // longer intends to emit (a dormant FileEmitter, a de-selected agent's
            // guidance file). Manifest-GATED: the delete predicate consults the
            // prior manifest's ownership, NOT raw gitignore membership. Runs after
            // all non-destructive writes + cleanup succeeded, before the new
            // manifest is written. The reap's targets are absent from the
            // ownedGuidancePaths / live-emitter sets, so the new manifest below
            // never re-records them.
            $reap = OrphanReaper::reapManifestOrphans(
                $projectRoot,
                $priorManifest,
                $intendedEmitterPaths,
                $preservedEmitterFqcns,
                $guidanceResult['ownedGuidancePaths'],
                $wrapperEmits['paths'],
                $checkOnly,
            );
            $writes = [...$writes, ...$reap['writes']];

            // A failed orphan delete keeps its ownership: surface it and carry
            // the entry forward so the next sync retries. (retained is always
            // empty under --check, so this loop is a no-op in check mode.)
            foreach ($reap['retained'] as $retainedPath) {
                $reapDiagnostics[] = Diagnostic::warning(
                    null,
                    sprintf(
                        'Could not delete orphaned boost-owned file "%s" (permission/filesystem error). Its ownership is retained so the next sync retries the cleanup; remove it by hand if it persists.',
                        $retainedPath,
                    ),
                );
            }

            // Persisted ownership manifest: NEVER on a check run.
            if (! $checkOnly) {
                $this->manifestWriter->write(
                    $projectRoot,
                    $guidanceResult['ownedGuidancePaths'],
                    $wrapperEmits['paths'],
                    $emitterResults,
                    $priorManifest,
                    $reap['retained'],
                    $ownableEmitterPaths,
                    $inConfigDir,
                    // The engine owns gitignore/cleanup enumeration; hand the writer the
                    // current on-disk managed files (the just-written block — this is the
                    // success path, so updateGitignore already ran) so it records skill/
                    // command emission targets without calling back into the engine.
                    // Claimable only: the enumeration is a raw directory walk, so it
                    // also sees files another tool wrote into the managed dirs.
                    // Recording one would adopt it — and the next sync, finding it in
                    // the prior manifest, would delete it.
                    ManagedFileOps::claimableManagedFiles(
                        $this->staleFileCleaner->enumerateManagedFiles($projectRoot, $this->readPriorGitignorePatterns($projectRoot)),
                        $writes,
                        $priorManifest,
                        $wrapperEmits['paths'],
                    ),
                );
            }
        }

        // Diagnostic surface for the render-fail-then-write safety gate:
        // operator-visible signal that guideline writes were skipped, naming
        // each failed source so they know which renderer / file to investigate.
        $renderFailDiagnostics = [];
        foreach ($guidelineRenderErrors as $errorMessage) {
            $renderFailDiagnostics[] = Diagnostic::warning(
                null,
                sprintf(
                    'Guideline render failed; the prior agent-guidance file content is preserved byte-for-byte (the wholesale markerless write is skipped this run). Run `vendor/bin/boost sync` again after resolving the render failure. Source: %s',
                    $errorMessage,
                ),
            );
        }

        // Unrenderable-source skips (silent-capability-loss guard): a host/vendor
        // skill or guideline whose extension no registered renderer claims was
        // dropped. Advisory — surfaced so the operator knows content didn't ship,
        // without failing the sync.
        $unrenderableDiagnostics = array_map(
            static fn (string $warning): Diagnostic => Diagnostic::warning(null, $warning),
            $skipWarnings,
        );

        // Dependency rescue observability: every pull is surfaced (INFO) so a
        // rescued skill never looks like tag filtering being broken; every
        // unsatisfiable demand, malformed `boost-requires` and dead link into a
        // dependency's files warns, naming the dependents so the consumer knows
        // what ships degraded.
        $dependencyDiagnostics = SkillDependencyDiagnostics::syncDiagnostics(
            $skillResolution['skills'],
            $skillResolution['dependencyPulls'],
            $skillResolution['dependencyWarnings'],
            $skillResolution['malformedRequires'],
        );

        // Conventions keep-reason observability (#87): when the `## Project
        // Conventions` block is KEPT, surface WHY — the artifact (skill / guidance
        // file) and the legacy ref / token / pointer pinning it open. INFO-level so
        // it stays quiet on a routine sync (shown under `-v`), never failing the
        // build; doctor + `where --conventions` surface the same reasons verbatim.
        $keepReasonDiagnostics = array_map(
            static fn (KeepReason $reason): Diagnostic => Diagnostic::info(null, 'Project Conventions block kept — ' . $reason->describe()),
            $guidanceResult['conventionsKeepReasons'],
        );

        // Advisory by design — see fanOut() for why these never join errors[].
        $commandWarningDiagnostics = array_map(
            static fn (string $warning): Diagnostic => Diagnostic::warning(null, $warning),
            $fanOutCommandWarnings,
        );

        return new SyncResult(
            writes: $writes,
            emitters: $emitterResults,
            // Conventions token errors (render-class) join errors[] so they fail
            // `boost sync --check` and strict validation (D7).
            errors: array_merge($fanOutErrors, $remoteErrors, $conventionsErrors),
            check: $checkOnly,
            tagFilteredSkillsCount: TagFilterNudge::count($config, $tagFilteredCount),
            hostShadows: $skillResolution['hostShadows'],
            hostGuidelineShadows: $hostGuidelineShadows,
            diagnostics: [
                ...$conventionsDiagnostics,
                ...$guidanceResult['diagnostics'],
                ...$cleanupResult['diagnostics'],
                ...$wrapperEmits['diagnostics'],
                ...$renderFailDiagnostics,
                ...SubagentDiagnostics::forResult($projectRoot, $subagents, SubagentPipeline::canEmit($this->agentTargets, $config), $writes, $priorManifest),
                ...$unrenderableDiagnostics,
                ...$dependencyDiagnostics,
                ...$emitterDiagnostics,
                ...$reapDiagnostics,
                ...$keepReasonDiagnostics,
                ...$staleManifestDiagnostics,
                ...$preservedForeignDiagnostics,
                ...$commandWarningDiagnostics,
                ...CommandSkillNameClash::diagnostics($projectRoot, $resolvedCommands, $resolvedSkills, $config, $this->agentTargets),
                ...ClaudeInstructionShadowCheck::diagnostics($projectRoot, $config, $writes, $resolvedGuidelines !== [] || $config->conventions !== []),
            ],
            conventionsBlockKept: $guidanceResult['conventionsBlockKept'],
            conventionsKeepReasons: $guidanceResult['conventionsKeepReasons'],
            conventionsEvaluated: $guidanceResult['conventionsEvaluated'],
            unchangedGuidancePaths: $guidanceResult['unchangedGuidancePaths'],
        );
    }

    /**
     * Extract the patterns boost-core previously gitignored, by reading
     * the managed block in `.gitignore`. Used by `cleanupStalePaths()` to
     * distinguish boost-emitted directories (safe to delete) from
     * operator-authored content (must be preserved).
     *
     * @return list<string>
     */
    private function readPriorGitignorePatterns(string $projectRoot): array
    {
        $gitignorePath = $projectRoot . '/.gitignore';
        if (! is_file($gitignorePath)) {
            return [];
        }

        $content = (string) @file_get_contents($gitignorePath);
        $start = strpos($content, GitignoreManager::START);
        if ($start === false) {
            return [];
        }

        $end = strpos($content, GitignoreManager::END, $start);
        if ($end === false) {
            return [];
        }

        $block = substr($content, $start, $end - $start);
        $patterns = [];
        $lines = preg_split('/\r?\n/', $block);
        foreach ($lines === false ? [] : $lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (str_starts_with($trimmed, '#')) {
                continue;
            }

            $patterns[] = $trimmed;
        }

        return $patterns;
    }

    /**
     * Build the reserved-path denylist for FileEmitter outputs. An emitter must
     * emit only to a path it alone owns; returning any of these is a contract
     * violation (arbitrary emitter paths could otherwise overwrite then later
     * reap core/operator files). Exact matches: guidance basenames +
     * `.gitignore`; per-sync wrapper-claimed paths. Prefix matches: source dirs
     * + `.boost/` + EVERY agent's skill/command roots — reserved regardless of
     * which agents are active, since an emitter must not write into
     * `.claude/skills/…` even when Claude is inactive (that surface may already
     * hold tracked content and would otherwise be claimed + reaped).
     *
     * @param  list<string>  $wrapperClaimedPaths
     * @return array{exact: array<string, true>, prefixes: list<string>}
     */
    private function reservedEmitterPaths(array $wrapperClaimedPaths): array
    {
        // Keys stored LOWERCASED: on a case-insensitive filesystem
        // (default macOS) `claude.md` resolves to the same on-disk file as
        // `CLAUDE.md`, so a case-sensitive compare would let an emitter dodge
        // the denylist with a case variant. Fold case unconditionally — an
        // emitter has no business emitting a case-variant of a reserved name on
        // any platform.
        $exact = [
            'claude.md' => true,
            'agents.md' => true,
            'gemini.md' => true,
            '.gitignore' => true,
        ];
        $prefixes = ['.ai/', 'resources/boost/', strtolower(SyncManifest::DIR) . '/', strtolower(SyncManifest::CONFIG_DIR) . '/'];
        foreach ($wrapperClaimedPaths as $wrapperPath) {
            $canonical = strtolower(ManagedFileOps::canonicalizeWrapperPath($wrapperPath));
            // Exact match (file claim) AND a descendant prefix: a wrapper
            // DIRECTORY claim like `.agents/skills/foo` owns its whole
            // subtree, so `.agents/skills/foo/SKILL.md` must also be reserved —
            // an emitter must not write into a wrapper-owned directory. Mirrors
            // the prefix-aware preservation in the reap path.
            $exact[$canonical] = true;
            $prefixes[] = $canonical . '/';
        }

        // EVERY agent's roots, from the FULL static catalog — NOT $this->
        // agentTargets (which may be a subset under non-default construction)
        // and NOT gated on active agents.
        foreach (self::allAgentTargets() as $target) {
            foreach ($target->gitignorePatterns() as $pattern) {
                $prefixes[] = strtolower($pattern);
            }
        }

        return ['exact' => $exact, 'prefixes' => array_values(array_unique($prefixes))];
    }

    /**
     * Is this path already ignored by a dir-level managed pattern (one ending
     * in `/`)? Used to dedup per-file wrapper entries against the dir glob.
     *
     * @param  list<string>  $patterns
     */
    private function isCoveredByDirPattern(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern !== '' && str_ends_with($pattern, '/') && str_starts_with($path, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{exact: array<string, true>, prefixes: list<string>}  $reserved
     */
    private function isReservedEmitterPath(string $relativePath, array $reserved): bool
    {
        // Case-fold the comparison for case-insensitive filesystems.
        $normalized = strtolower(ltrim($relativePath, '/'));
        if (isset($reserved['exact'][$normalized])) {
            return true;
        }

        foreach ($reserved['prefixes'] as $prefix) {
            if ($prefix !== '' && str_starts_with($normalized, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does the prior manifest own a `file` entry that is
     * the SAME physical file (inode) as $relativePath under a different path
     * spelling? On a case-insensitive filesystem an emitter that renames its
     * output by CASE only (`.Dummy/output.txt` → `.dummy/output.txt`) writes the
     * same inode; the prior entry is under the old casing so an exact
     * `has()` misses it. Matching by inode carries ownership forward to the new
     * spelling so the file is still reaped on a LATER dormant sync (rather than
     * leaking). INODE identity (not case-folding) keeps this SAFE on
     * case-sensitive filesystems: `.Dummy` and `.dummy` are distinct inodes
     * there, so a genuinely-separate operator file is never falsely claimed.
     * Where inodes are unavailable (`ino === 0`, some Windows volumes) this
     * returns false — ownership isn't transferred (benign leak, not a wrong
     * claim).
     */
    private function priorOwnsSameInode(SyncManifest $priorManifest, string $projectRoot, string $relativePath): bool
    {
        $stat = @stat($projectRoot . '/' . $relativePath);
        if ($stat === false || $stat['ino'] <= 0) {
            return false;
        }

        foreach ($priorManifest->entries as $priorPath => $entry) {
            if ($entry['category'] !== SyncManifest::CATEGORY_FILE) {
                continue;
            }

            if ($priorPath === $relativePath) {
                continue;
            }

            $priorStat = @stat($projectRoot . '/' . $priorPath);
            if ($priorStat !== false && $priorStat['ino'] === $stat['ino'] && $priorStat['dev'] === $stat['dev']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $wrapperClaimedPaths  paths declared by
     *   `BoostWrapper` classes from installed wrapper packages — included in
     *   the managed `.gitignore` block so bare-CLI sync doesn't drop wrapper-
     *   emitted files from gitignore tracking (which would leak them into
     *   the operator's git working set).
     */
    private function updateGitignore(string $projectRoot, BoostConfig $config, bool $checkOnly, array $wrapperClaimedPaths = [], bool $includeManifestDir = false, bool $inConfigDir = false, ?string $localConventionsPattern = null): ?WrittenFile
    {
        $patterns = [];
        foreach ($this->agentTargets as $target) {
            if (! $config->hasAgent($target->agent())) {
                continue;
            }

            foreach ($target->gitignorePatterns() as $pattern) {
                $patterns[] = $pattern;
            }
        }

        $patterns = [...$patterns, ...LocalConventionsLoader::managedIgnoreLines($patterns, $localConventionsPattern)];

        // The legacy root `.boost/` (on the `.config/` layout) is kept ignored
        // PERMANENTLY — independent of whether this sync writes a manifest — so a
        // teammate's stale root `.boost/manifest.json` never surfaces as untracked
        // mid-migration, even when the migrated project owns nothing this sync and
        // emits no manifest. See SyncManifest::legacyIgnorePatternsFor.
        $patterns = [...$patterns, ...SyncManifest::legacyIgnorePatternsFor($inConfigDir)];

        // Ignore the ACTIVE sync ownership manifest dir. Added when this sync will
        // write a manifest ($includeManifestDir) OR any remote source is declared —
        // the remote-skill orphan ledger now lives inside this dir (0.19.0+), so its
        // presence alone requires the dir be ignored even if no ownership manifest
        // is written. enumerateManagedFiles() skips this dir so the stale-cleanup
        // pass never deletes the manifest (or ledger) it relies on.
        if ($includeManifestDir || $config->remoteSkills !== []) {
            $patterns[] = SyncManifest::activeIgnorePatternFor($inConfigDir);
        }

        // Wrapper-claimed paths land in the managed block so bare-CLI sync
        // doesn't silently drop them. Pattern format matches what agent targets
        // emit (no leading slash) so subsequent reads via
        // readPriorGitignorePatterns + enumerateManagedFiles produce the
        // same key form as `WrittenFile::$relativePath`. Without the form
        // match, cleanup-pass's `$writtenPaths` check misses files just
        // written by sync and falsely classifies them stale.
        //
        // Filter known guideline-file basenames (CLAUDE.md / AGENTS.md /
        // GEMINI.md): those use ManagedRegion + are operator-tracked, never
        // wholesale-replaced. Adding them to the gitignore-managed manifest
        // would route them through cleanupStaleManagedFiles, which deletes
        // the WHOLE file when stale — destroying operator-authored content
        // outside boost-core's managed markers. The wrapper contract is for
        // files that need stale-cleanup-exclusion; guideline files don't fit
        // that surface.
        foreach ($wrapperClaimedPaths as $wrapperPath) {
            $normalized = ltrim($wrapperPath, '/');
            if ($this->staleFileCleaner->isGuidelineFilePath($normalized)) {
                continue;
            }

            // Dedup against dir-level patterns. The agent-target globs above
            // (e.g. `.claude/skills/`) already ignore everything beneath them,
            // so a per-file wrapper entry like `.claude/skills/foo/SKILL.md` is
            // pure bloat that re-grows the managed block on every sync (one line
            // per injected skill × every shared+dedicated root). Skip any path a
            // dir-level pattern already covers — keep the compact dir-level
            // shape.
            if ($this->isCoveredByDirPattern($normalized, $patterns)) {
                continue;
            }

            $patterns[] = $normalized;
        }

        $absolute = $projectRoot . '/.gitignore';
        $existing = is_file($absolute) ? @file_get_contents($absolute) : null;
        $existing = $existing === false ? null : $existing;

        $rendered = $this->gitignoreManager->render($existing, $patterns);
        if ($rendered === null) {
            return null;
        }

        try {
            return $this->writer->write(
                $projectRoot,
                new PendingWrite('.gitignore', $rendered),
                $checkOnly,
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<DiscoveredVendor>
     */
    private function discoverAllowedVendors(BoostConfig $config): array
    {
        $allowed = [];
        foreach ($this->vendorScanner->discover() as $vendor) {
            if ($config->isVendorAllowed($vendor->name)) {
                $allowed[] = $vendor;
            }
        }

        return $allowed;
    }

    /**
     * For a host skill that shadows an allowlisted vendor's skill of the
     * same name, return both source-file paths so `boost where --diff`
     * can compute a unified diff of the override against the upstream
     * copy. Returns null when:
     *
     *  - no host skill named `$skillName` exists, OR
     *  - the host skill is NOT shadowing a vendor (no allowlisted vendor
     *    publishes a skill of the same name), OR
     *  - the shadowed vendor's source file is unreadable.
     *
     * Remote skill sources are NOT considered — the shadow concept
     * applies to scanned Composer vendors (the `withAllowedVendors`
     * pipeline), not the `withRemoteSkills` cache-backed pipeline.
     *
     * @return array{hostPath: string, vendorPath: string, vendor: string}|null
     */
    public function resolveSkillShadowPaths(string $projectRoot, string $skillName): ?array
    {
        $projectRoot = rtrim($projectRoot, '/');
        $config = $this->configLoader->load($projectRoot, $this->configFile);

        if (! is_dir($config->skillsPath)) {
            return null;
        }

        // Match what `resolveSkills()` does internally so `--diff` agrees
        // with `boost where` / `boost sync --check`: pass the configured
        // renderer dispatcher so `.blade.php`-style skills are discovered,
        // and tag-filter the vendor's skill set so a `withTags()` drop
        // doesn't leak into the diff.
        $dispatcher = new SkillRendererDispatcher($config->skillRenderers);

        $hostPath = null;
        foreach ($this->skillLoader->load($config->skillsPath, null, $dispatcher, projectRoot: $projectRoot) as $hostSkill) {
            if ($hostSkill->name === $skillName) {
                $hostPath = $hostSkill->sourcePath;

                break;
            }
        }

        if ($hostPath === null) {
            return null;
        }

        $allowedVendors = $this->discoverAllowedVendors($config);
        foreach ($allowedVendors as $vendor) {
            if ($vendor->skillsPath === null) {
                continue;
            }

            $vendorSkills = [];
            foreach ($this->skillLoader->load($vendor->skillsPath, $vendor->name, $dispatcher, projectRoot: $projectRoot) as $vendorSkill) {
                $vendorSkills[] = $vendorSkill;
            }

            $kept = $this->skillTagFilter->filter($vendorSkills, $config)['kept'];

            foreach ($kept as $vendorSkill) {
                if ($vendorSkill->name === $skillName) {
                    return [
                        'hostPath' => $hostPath,
                        'vendorPath' => $vendorSkill->sourcePath,
                        'vendor' => $vendor->name,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Guideline analogue of {@see resolveSkillShadowPaths()}. For a
     * host guideline that shadows a TAG-ELIGIBLE allowlisted-vendor guideline of
     * the same name, return both source-file paths so `boost where --diff` can
     * diff the override against the upstream copy. Returns null when no host
     * guideline named `$guidelineName` exists, or it isn't shadowing a
     * tag-eligible vendor guideline.
     *
     * Tag-eligibility is enforced exactly as `resolveGuidelines()` does — the
     * vendor's guidelines are tag-filtered before the name match, so a
     * tag-filtered-out vendor copy is NOT a diff target (it isn't being
     * shadowed). This keeps `--diff` consistent with what `boost where` reports.
     *
     * Returns ALL tag-eligible vendor matches (a host guideline can shadow the
     * same-named guideline from MULTIPLE allowlisted vendors) so the caller can
     * detect ambiguity — `--diff` can't pick one when more than one matches.
     * Empty list = not shadowing.
     *
     * @return list<array{hostPath: string, vendorPath: string, vendor: string}>
     */
    public function resolveGuidelineShadowPaths(string $projectRoot, string $guidelineName): array
    {
        $projectRoot = rtrim($projectRoot, '/');
        $config = $this->configLoader->load($projectRoot, $this->configFile);

        if (! is_dir($config->guidelinesPath)) {
            return [];
        }

        $dispatcher = new SkillRendererDispatcher($config->skillRenderers);

        $hostPath = null;
        foreach ($this->guidelineLoader->load($config->guidelinesPath, null, $dispatcher, projectRoot: $projectRoot) as $hostGuideline) {
            if ($hostGuideline->name === $guidelineName) {
                $hostPath = $hostGuideline->sourcePath;

                break;
            }
        }

        if ($hostPath === null) {
            return [];
        }

        /** @var list<array{hostPath: string, vendorPath: string, vendor: string}> $matches */
        $matches = [];
        $allowedVendors = $this->discoverAllowedVendors($config);
        foreach ($allowedVendors as $vendor) {
            if ($vendor->guidelinesPath === null) {
                continue;
            }

            $vendorGuidelines = [];
            foreach ($this->guidelineLoader->load($vendor->guidelinesPath, $vendor->name, $dispatcher, projectRoot: $projectRoot) as $vendorGuideline) {
                $vendorGuidelines[] = $vendorGuideline;
            }

            // Tag-filter exactly as resolveGuidelines() does — only
            // tag-eligible vendor guidelines can be shadowed.
            foreach ($this->guidelineTagFilter->filter($vendorGuidelines, $config) as $vendorGuideline) {
                if ($vendorGuideline->name === $guidelineName) {
                    $matches[] = [
                        'hostPath' => $hostPath,
                        'vendorPath' => $vendorGuideline->sourcePath,
                        'vendor' => $vendor->name,
                    ];
                }
            }
        }

        return $matches;
    }

    /**
     * Load host + vendor skills, tag-filter each vendor's set, resolve
     * collisions. Vendor skills are filtered BEFORE resolution so only
     * shippable skills compete (see SkillTagFilter docblock); host skills
     * are never filtered — the project authored them.
     *
     * @param  list<DiscoveredVendor>  $allowedVendors
     * @param  array<string, list<Skill>>  $injectedVendorSkills  Caller-supplied pre-built skills keyed by source vendor. Tag-filtered before merging into the vendor map. Mirrors the remote-ingest path; see `sync()` docblock.
     * @param  list<string>  $skipWarnings  Out-param: SKILL.* files skipped for lack of a registered renderer (surfaced as advisory warnings).
     * @return array{skills: list<Skill>, droppedNames: list<string>, tagFilteredCount: int, remoteErrors: list<string>, hostShadows: list<array{skill: string, shadowedVendor: string}>, dependencyPulls: list<array{name: string, requiredBy: string, vendor: string}>, dependencyWarnings: list<array{name: string, dependents: list<string>, reason: 'excluded'|'missing'}>, malformedRequires: list<string>}  `remoteErrors` carries both per-source remote ingest failures (lenient mode) and per-file render failures. `hostShadows` records host `.ai/skills/<name>` shadowing an allowlisted-vendor skill of the same name. The three dependency keys mirror {@see SkillDependencyResolver::resolve()} post-fixup.
     */
    private function resolveSkills(string $projectRoot, BoostConfig $config, array $allowedVendors, bool $force, array $injectedVendorSkills = [], bool $checkOnly = false, array &$skipWarnings = []): array
    {
        // Per-sync renderer dispatcher — built from the just-loaded config.
        // Cannot live as a ctor field on SyncEngine because BoostConfig is
        // only known inside sync() (lifecycle constraint).
        $dispatcher = new SkillRendererDispatcher($config->skillRenderers);

        /** @var list<string> $renderErrors */
        $renderErrors = [];

        $hostSkills = [];
        if (is_dir($config->skillsPath)) {
            foreach ($this->skillLoader->load($config->skillsPath, null, $dispatcher, $renderErrors, $skipWarnings, $projectRoot) as $hostSkill) {
                $hostSkills[] = $hostSkill;
            }
        }

        /** @var array<string, list<Skill>> $vendorSkills */
        $vendorSkills = [];
        /** @var list<string> $droppedNames */
        $droppedNames = [];
        $tagFilteredCount = 0;
        /** @var array<string, array{tagMismatch: list<Skill>, excluded: list<Skill>}> $retainedDrops */
        $retainedDrops = [];
        foreach ($allowedVendors as $vendor) {
            if ($vendor->skillsPath === null) {
                continue;
            }

            // Eager-collect so the renderErrors out-param accumulates per
            // call site (Symfony Finder is lazy, but the SkillTagFilter
            // iterates the result once and the errors-out reference must
            // be wired through that iteration).
            $loaded = [];
            foreach ($this->skillLoader->load($vendor->skillsPath, $vendor->name, $dispatcher, $renderErrors, $skipWarnings, $projectRoot) as $vendorSkill) {
                $loaded[] = $vendorSkill;
            }

            $filtered = $this->skillTagFilter->filter(
                $loaded,
                $config,
            );
            $vendorSkills[$vendor->name] = $filtered['kept'];
            foreach ($filtered['droppedNames'] as $name) {
                $droppedNames[] = $name;
            }

            // Separate accumulator for the nudge: sum per-vendor, NO
            // cross-vendor name dedup. Two vendors each dropping a
            // tag-filtered skill named `code-review` are two real hidden
            // skills, not one.
            $tagFilteredCount += $filtered['droppedByTag'];

            if ($filtered['tagMismatchDrops'] !== [] || $filtered['excludedDrops'] !== []) {
                $retainedDrops[$vendor->name] = [
                    'tagMismatch' => $filtered['tagMismatchDrops'],
                    'excluded' => $filtered['excludedDrops'],
                ];
            }
        }

        $this->injectedVendorMerger->mergeSkills($injectedVendorSkills, $vendorSkills, $droppedNames, $tagFilteredCount, $config, $retainedDrops);

        $remote = $this->remoteCoordinator->ingestIntoVendorMap(
            $config,
            $vendorSkills,
            $droppedNames,
            $tagFilteredCount,
            $dispatcher,
            $checkOnly,
            $retainedDrops,
        );

        /** @var list<array{skill: string, shadowedVendor: string}> $hostShadows */
        $hostShadows = [];
        $resolvedSkillList = $this->skillResolver->resolve($hostSkills, $vendorSkills, $force, $hostShadows);

        // Ship-closure: every shipped skill's `boost-requires` must ship too,
        // rescuing tag-dropped candidates where needed. Runs identically under
        // --check — the candidate pool is whatever this run could see (uncached
        // remote sources are already would-fetch advisories in check mode).
        $dependencies = $this->skillDependencyResolver->resolve($resolvedSkillList, $retainedDrops, $force);
        $resolvedSkillList = $dependencies['skills'];

        $rescuedNames = array_column($dependencies['pulls'], 'name');
        if ($rescuedNames !== []) {
            // A rescued name shipped after all: the pruner must leave its emit
            // dirs alone, and the silent-filter nudge must not count it.
            $droppedNames = array_values(array_diff($droppedNames, $rescuedNames));
            $tagFilteredCount = max(0, $tagFilteredCount - count($rescuedNames));
        }

        return [
            'skills' => $resolvedSkillList,
            // Deduped — the pruner only needs each name once for lookup.
            'droppedNames' => array_values(array_unique($droppedNames)),
            // Summed — the nudge needs the real total per-vendor.
            'tagFilteredCount' => $tagFilteredCount,
            // Per-source remote ingest failures (warn-and-skip mode) + per-file render failures.
            'remoteErrors' => array_merge($remote['errors'], $renderErrors),
            // Host shadowed an allowlisted vendor skill of the same name —
            // surfaced for SyncCommand to log so consumers can audit which
            // version actually shipped.
            'hostShadows' => $hostShadows,
            'dependencyPulls' => $dependencies['pulls'],
            'dependencyWarnings' => $dependencies['warnings'],
            'malformedRequires' => $dependencies['malformedRequires'],
        ];
    }

    /**
     * Load host + vendor guidelines, tag-filter each vendor's set, resolve
     * them. Vendor guidelines are filtered BEFORE resolution so only
     * shippable ones compete; host guidelines are never filtered — the
     * project authored them. Unlike `resolveSkills()`, two vendors may ship
     * the same name: see {@see GuidelineResolver::resolve()}.
     *
     * @param  list<DiscoveredVendor>  $allowedVendors
     * @param  array<string, list<Guideline>>  $injectedVendorGuidelines  Caller-supplied pre-built guidelines keyed by source vendor. Tag-filtered before merging into the vendor map. Mirrors `resolveSkills()`'s injection path.
     * @param  list<string>  $renderErrors  Out-param: render failures (lenient mode) accumulate here for caller-side surfacing in SyncResult::errors.
     * @param  list<array{guideline: string, shadowedVendor: string}>  $hostGuidelineShadows  Out-param: host `.ai/guidelines/<name>` shadowing a tag-eligible allowlisted-vendor guideline of the same name. Surfaced in `boost where` / `boost sync`.
     * @param  list<string>  $skipWarnings  Out-param: guideline files skipped for lack of a registered renderer (surfaced as advisory warnings).
     * @return list<Guideline>
     */
    private function resolveGuidelines(string $projectRoot, BoostConfig $config, array $allowedVendors, bool $force, array $injectedVendorGuidelines = [], array &$renderErrors = [], array &$hostGuidelineShadows = [], array &$skipWarnings = []): array
    {
        $dispatcher = new SkillRendererDispatcher($config->skillRenderers);

        $hostGuidelines = [];
        if (is_dir($config->guidelinesPath)) {
            foreach ($this->guidelineLoader->load($config->guidelinesPath, null, $dispatcher, $renderErrors, $skipWarnings, $projectRoot) as $hostGuideline) {
                $hostGuidelines[] = $hostGuideline;
            }
        }

        /** @var array<string, list<Guideline>> $vendorGuidelines */
        $vendorGuidelines = [];
        foreach ($allowedVendors as $vendor) {
            if ($vendor->guidelinesPath !== null) {
                $loaded = [];
                foreach ($this->guidelineLoader->load($vendor->guidelinesPath, $vendor->name, $dispatcher, $renderErrors, $skipWarnings, $projectRoot) as $vendorGuideline) {
                    $loaded[] = $vendorGuideline;
                }

                $vendorGuidelines[$vendor->name] = $this->guidelineTagFilter->filter($loaded, $config);
            }
        }

        $this->injectedVendorMerger->mergeGuidelines($injectedVendorGuidelines, $vendorGuidelines, $config);

        return $this->guidelineResolver->resolve($hostGuidelines, $vendorGuidelines, $force, $hostGuidelineShadows);
    }

    /**
     * Load host commands from `.ai/commands/`. Host-only — vendor commands,
     * tag-filtering, and collision resolution are not yet supported. A command
     * that shares a name with a resolved skill is not resolved either: both
     * emit, and {@see CommandSkillNameClash} warns.
     *
     * @return list<Command>
     */
    private function resolveCommands(BoostConfig $config): array
    {
        if (! is_dir($config->commandsPath)) {
            return [];
        }

        return iterator_to_array($this->commandLoader->load($config->commandsPath), false);
    }

    /**
     * @return list<EmitterResult>
     */
    /**
     * @param  array{exact: array<string, true>, prefixes: list<string>}  $reservedPaths
     * @param  list<Diagnostic>  $emitterDiagnostics  collected by-ref (reserved-path rejections + first-adoption warnings)
     * @param  array<string, true>  $ownableEmitterPaths  collected by-ref: emitter outputs boost may OWN (fresh writes or already-owned) — only these become manifest-recorded + reapable
     * @return list<EmitterResult>
     */
    private function runEmitters(
        string $projectRoot,
        BoostConfig $config,
        SyncContext $context,
        bool $checkOnly,
        SyncManifest $priorManifest,
        array $reservedPaths,
        array &$emitterDiagnostics,
        array &$ownableEmitterPaths,
    ): array {
        $allowedVendors = $config->allowedVendors;
        $discovered = $this->emitterDiscovery->discover($allowedVendors);

        /** @var list<EmitterResult> $results */
        $results = [];
        /** @var array<string, string> $claimedPaths Path → emitter FQCN, for collision detection. */
        $claimedPaths = [];

        foreach ($discovered as $emitter) {
            if ($config->isEmitterDisabled($emitter->fqcn)) {
                $results[] = new EmitterResult(
                    fqcn: $emitter->fqcn,
                    vendor: $emitter->vendor,
                    action: EmitterAction::DISABLED,
                    relativePath: null,
                    reason: 'Disabled via withDisabledEmitters() in boost.php.',
                );

                continue;
            }

            foreach ($this->runOneEmitter($emitter, $context, $projectRoot, $checkOnly, $claimedPaths, $priorManifest, $reservedPaths, $emitterDiagnostics, $ownableEmitterPaths) as $result) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * @param  array<string, string>  $claimedPaths
     * @param  array{exact: array<string, true>, prefixes: list<string>}  $reservedPaths
     * @param  list<Diagnostic>  $emitterDiagnostics
     * @param  array<string, true>  $ownableEmitterPaths
     * @return list<EmitterResult>  one per emitted file, or a single skip/error result
     */
    private function runOneEmitter(
        DiscoveredEmitter $emitter,
        SyncContext $context,
        string $projectRoot,
        bool $checkOnly,
        array &$claimedPaths,
        SyncManifest $priorManifest,
        array $reservedPaths,
        array &$emitterDiagnostics,
        array &$ownableEmitterPaths,
    ): array {
        // emit() returns iterable<EmittedFile> — zero (skip), one, or many. The
        // iteration is INSIDE the try: a generator emit() body runs lazily, so an
        // exception thrown mid-yield surfaces here (not at the call), and must
        // still be recorded as `errored` rather than aborting the whole sync.
        try {
            $files = [];
            foreach ($emitter->emitter->emit($context) as $file) {
                if ($file instanceof EmittedFile) {
                    $files[] = $file;
                }
            }
        } catch (Throwable $throwable) {
            return [new EmitterResult(
                fqcn: $emitter->fqcn,
                vendor: $emitter->vendor,
                action: EmitterAction::ERRORED,
                relativePath: null,
                reason: $throwable->getMessage(),
            )];
        }

        if ($files === []) {
            return [new EmitterResult(
                fqcn: $emitter->fqcn,
                vendor: $emitter->vendor,
                action: EmitterAction::SKIPPED,
                relativePath: null,
                reason: 'emit() returned no files.',
            )];
        }

        $results = [];
        foreach ($files as $file) {
            $results[] = $this->processEmittedFile($file, $emitter, $projectRoot, $checkOnly, $claimedPaths, $priorManifest, $reservedPaths, $emitterDiagnostics, $ownableEmitterPaths);
        }

        return $results;
    }

    /**
     * Validate + write ONE emitted file, returning its outcome. Path
     * canonicalization, the reserved-path denylist, cross-emitter collision
     * tracking, the write, and the first-adoption ownership gate all apply
     * per file, so an emitter returning N files yields N {@see EmitterResult}s.
     *
     * @param  array<string, string>  $claimedPaths
     * @param  array{exact: array<string, true>, prefixes: list<string>}  $reservedPaths
     * @param  list<Diagnostic>  $emitterDiagnostics
     * @param  array<string, true>  $ownableEmitterPaths
     */
    private function processEmittedFile(
        EmittedFile $emitted,
        DiscoveredEmitter $emitter,
        string $projectRoot,
        bool $checkOnly,
        array &$claimedPaths,
        SyncManifest $priorManifest,
        array $reservedPaths,
        array &$emitterDiagnostics,
        array &$ownableEmitterPaths,
    ): EmitterResult {

        // Canonicalize the emitter path ONCE before every downstream use —
        // reserved-path check, collision tracking, manifest
        // recording, orphan matching. FileWriter resolves `./CLAUDE.md` and
        // `foo/./bar.md` to the same on-disk file, so without this an emitter
        // could (a) dodge the reserved-path denylist with a `.`-segment
        // spelling, and (b) make a later spelling change (`./foo.txt` →
        // `foo.txt`) look like a dormant orphan and reap the just-written live
        // file. Collapsing `.`/empty segments + normalizing separators here
        // makes the string boost stores and the string boost matches identical.
        $relativePath = ManagedFileOps::canonicalizeWrapperPath($emitted->relativePath);
        if ($relativePath === '') {
            return new EmitterResult(
                fqcn: $emitter->fqcn,
                vendor: $emitter->vendor,
                action: EmitterAction::SKIPPED,
                relativePath: $emitted->relativePath,
                reason: 'emit() returned an empty/invalid path; write skipped.',
            );
        }

        // Reserved-path denylist. An emitter must emit only to a path it alone
        // owns — never a guidance file, .gitignore, .boost/, a source dir, an
        // agent skill/command root, or a wrapper-claimed path. Reject (skip the
        // write) + surface a diagnostic; do NOT trip $hasAnyError (a misbehaving
        // emitter must not block the whole sync's reap/manifest), and never
        // track/reap the path.
        if ($this->isReservedEmitterPath($relativePath, $reservedPaths)) {
            $emitterDiagnostics[] = Diagnostic::warning(
                null,
                sprintf(
                    'Emitter %s returned reserved path "%s" (owned by boost-core or the operator); the write was skipped. Emit to a path unique to your package.',
                    $emitter->fqcn,
                    $emitted->relativePath,
                ),
            );

            return new EmitterResult(
                fqcn: $emitter->fqcn,
                vendor: $emitter->vendor,
                action: EmitterAction::SKIPPED,
                relativePath: $relativePath,
                reason: 'Reserved path — owned by boost-core or the operator; write skipped.',
            );
        }

        if (isset($claimedPaths[$relativePath])) {
            return new EmitterResult(
                fqcn: $emitter->fqcn,
                vendor: $emitter->vendor,
                action: EmitterAction::ERRORED,
                relativePath: $relativePath,
                reason: sprintf(
                    'Path "%s" already claimed by emitter %s.',
                    $relativePath,
                    $claimedPaths[$relativePath],
                ),
            );
        }

        $claimedPaths[$relativePath] = $emitter->fqcn;

        // First-adoption warn: capture pre-existence BEFORE the write so a
        // takeover of an operator file boost has no ownership record of is
        // surfaced (never silently adopted-then-later-reaped).
        $preExisted = is_file($projectRoot . '/' . $relativePath);

        try {
            $write = $this->writer->write(
                $projectRoot,
                new PendingWrite($relativePath, $emitted->content),
                $checkOnly,
            );
        } catch (Throwable $throwable) {
            return new EmitterResult(
                fqcn: $emitter->fqcn,
                vendor: $emitter->vendor,
                action: EmitterAction::ERRORED,
                relativePath: $relativePath,
                reason: $throwable->getMessage(),
            );
        }

        // Ownership gate: boost may OWN — and therefore later
        // REAP — an emitter output ONLY when it created the file fresh
        // (`! $preExisted`) or already owned it (in the prior manifest). A
        // first-time takeover of a pre-existing file boost has no record of is
        // NOT claimed: the emitter overwrote it this run (its prior content is in
        // git), but boost will never reap it on dormancy — that would delete an
        // operator file the emitter merely clobbered once. Only ownable paths are
        // recorded in the manifest (see recordEmitterOutputs).
        $ownsOutput = ! $preExisted
            || $priorManifest->has($relativePath)
            || $this->priorOwnsSameInode($priorManifest, $projectRoot, $relativePath);
        if ($ownsOutput && in_array($write->action, [WriteAction::WROTE, WriteAction::UNCHANGED], true)) {
            $ownableEmitterPaths[$relativePath] = true;
        }

        if ($write->action === WriteAction::WROTE && $preExisted && ! $priorManifest->has($relativePath)) {
            $emitterDiagnostics[] = Diagnostic::warning(
                null,
                sprintf(
                    'Emitter %s wrote over pre-existing file "%s" that boost-core has no ownership record of. The prior content is in git. boost-core will NOT manage or reap it — no ownership is claimed on a first-time takeover. To have boost own it, remove the pre-existing file before the emitter first runs.',
                    $emitter->fqcn,
                    $relativePath,
                ),
            );
        }

        return new EmitterResult(
            fqcn: $emitter->fqcn,
            vendor: $emitter->vendor,
            action: $this->mapWriteAction($write->action),
            relativePath: $write->relativePath,
            reason: null,
        );
    }

    private function mapWriteAction(WriteAction $action): EmitterAction
    {
        return match ($action) {
            WriteAction::WROTE => EmitterAction::WROTE,
            WriteAction::UNCHANGED => EmitterAction::UNCHANGED,
            WriteAction::WOULD_WRITE => EmitterAction::WOULD_WRITE,
            WriteAction::SKIPPED_SYMLINK => EmitterAction::SKIPPED,
            WriteAction::DELETED, WriteAction::WOULD_DELETE => throw new LogicException(
                'Emitter writes never produce a delete action.',
            ),
        };
    }

    /**
     * Preview (check) or prune (real) DEAD (broken) symlinks across ALL agent
     * dirs — configured or not — so a de-configured agent's dir (e.g. `.cursor/`
     * after dropping CURSOR) also sheds its symlink-era orphans. A broken link
     * points nowhere, so removal is always safe; live symlinks are never touched
     * (see {@see AgentDirSymlinkScanner}). The FULL target set is used, not
     * `$this->agentTargets`: a subset-constructed engine (a wrapper, or a test)
     * would otherwise leave stale links under agents outside its fan-out
     * untouched, while `boost doctor` (which scans `allAgentTargets()`) still
     * reports them. Each removal is a DELETED write so it flows into the
     * `deleted=N` summary + delete-attribution (#147); under `--check` the
     * read-only `scan()` previews the same dead set as WOULD_DELETE, so
     * `sync --check` predicts the prune a real sync performs.
     *
     * Known residual (narrow): when a dead link sits at a path this sync also
     * emits, a real sync prunes it FIRST then writes the file (DELETED + WROTE),
     * but `--check` leaves the link on disk, so the later FileWriter reports
     * SKIPPED_SYMLINK instead of WOULD_WRITE — the delete is previewed, the
     * replacement write is not. Closing this needs the pruned-dead set threaded
     * into the fan-out's write path; deferred with the SyncEngine decomposition.
     *
     * @return list<WrittenFile>
     */
    private function deadSymlinkWrites(string $projectRoot, bool $checkOnly): array
    {
        $scanner = new AgentDirSymlinkScanner();
        $dead = $checkOnly
            ? $scanner->scan($projectRoot, self::allAgentTargets())['dead']
            : $scanner->pruneDead($projectRoot, self::allAgentTargets());
        $action = $checkOnly ? WriteAction::WOULD_DELETE : WriteAction::DELETED;

        return array_map(
            static fn (string $link): WrittenFile => new WrittenFile($link, $projectRoot . '/' . $link, $action),
            $dead,
        );
    }

    /**
     * @param  list<Skill>  $skills
     * @param  list<Guideline>  $guidelines
     * @param  list<Command>  $commands
     * @param  list<Subagent>  $subagents
     * @param  list<string>  $droppedSkillNames  Names dropped by SkillTagFilter — candidates for pruning.
     * @param  list<string>  $guidelineRenderErrors  Render failures captured
     *         by `resolveGuidelines()`. When non-empty, the per-target
     *         guideline-file PendingWrite is skipped — preserves the prior
     *         managed-region body. Without this gate, a single failed
     *         renderer (Blade, custom, etc.) silently emits an incomplete
     *         concatenation that overwrites operator-visible content
     *         (CLAUDE.md guideline body). Matches the safety contract the
     *         clean-slate pass already gets via `$hasAnyError`.
     * @return array{0: list<WrittenFile>, 1: list<string>, 2: list<string>} Element 2 is
     *         command-transpile advisory warnings, deliberately kept out of element 1
     *         (fatal errors) — see the routing note at the loop that collects them.
     */
    private function fanOut(
        string $projectRoot,
        BoostConfig $config,
        array $skills,
        array $guidelines,
        array $commands,
        array $subagents,
        array $droppedSkillNames,
        bool $checkOnly,
        array $guidelineRenderErrors = [],
    ): array {
        /** @var list<WrittenFile> $writes */
        $writes = [];
        /** @var list<string> $errors */
        $errors = [];
        /** @var list<string> $commandWarnings */
        $commandWarnings = [];

        $toPrune = $this->filteredSkillPruner->candidates($skills, $droppedSkillNames);
        $skipGuidelineWrites = $guidelineRenderErrors !== [];

        // Prune (real) or preview (check) DEAD symlinks across all agent dirs —
        // see deadSymlinkWrites().
        $writes = [...$writes, ...$this->deadSymlinkWrites($projectRoot, $checkOnly)];

        foreach ($this->agentTargets as $target) {
            if (! $config->hasAgent($target->agent())) {
                continue;
            }

            foreach ($toPrune as $name) {
                $pruned = $this->filteredSkillPruner->prune($projectRoot, $target, $name, $checkOnly);
                if ($pruned instanceof WrittenFile) {
                    $writes[] = $pruned;
                }
            }

            $targetGuidelineFile = $target->guidelinesFileRelative();
            foreach ($target->plan($skills, $guidelines) as $pending) {
                // Per-source render-error gate: when ANY guideline failed to
                // render, skip the concatenated guideline-file write to
                // preserve the prior managed-region body byte-for-byte.
                // Skills are emitted as individual files so a per-skill
                // render failure only affects that skill's emission — the
                // clean-slate pass's existing error gate covers their
                // preservation. Guidelines concat into one file, so a single
                // failure poisons the whole output without this gate.
                if ($skipGuidelineWrites && $targetGuidelineFile !== null && $pending->relativePath === $targetGuidelineFile) {
                    continue;
                }

                $this->writeAndPrune($projectRoot, $pending, $target, $checkOnly, $writes, $errors);
            }

            // One loop for both: flat per-file emissions with no guideline-style
            // gating, and a target lacking either surface contributes no writes.
            $planned = $target->planCommands($commands);
            foreach ([...$planned['writes'], ...$target->planSubagents($subagents)] as $pending) {
                $this->writeAndPrune($projectRoot, $pending, $target, $checkOnly, $writes, $errors);
            }

            // Advisory, not fatal: a lossy transpile still writes the command
            // body verbatim. Parking these in $errors made a normal sync report
            // errors — a non-zero exit that broke `composer install` through
            // `project-boost:sync`'s post-install-cmd wiring, and a $hasAnyError
            // that skipped the clean-slate pass, the reap and the manifest write.
            foreach ($planned['warnings'] as $warning) {
                $commandWarnings[] = $warning;
            }
        }

        return [$writes, $errors, $commandWarnings];
    }

    /**
     * Write one PendingWrite and, on success, best-effort delete the obsolete
     * flat sibling left behind by an older boost-core run.
     *
     * @param  list<WrittenFile>  $writes  Mutated in place with the WrittenFile on success.
     * @param  list<string>  $errors  Mutated in place with a formatted message on failure.
     */
    private function writeAndPrune(
        string $baseDir,
        PendingWrite $pending,
        AgentTarget $target,
        bool $checkOnly,
        array &$writes,
        array &$errors,
    ): void {
        try {
            $writes[] = $this->writer->write($baseDir, $pending, $checkOnly);
            if (! $checkOnly) {
                $this->pruneLegacyFlatSibling($baseDir, $pending);
            }
        } catch (Throwable $throwable) {
            $errors[] = sprintf(
                'Failed to write %s for %s: %s',
                $pending->relativePath,
                $target->agent()->value,
                $throwable->getMessage(),
            );
        }
    }

    /**
     * For a skill's ENTRY write (`<name>/SKILL.md`), delete the obsolete flat
     * sibling at `<name>.md` left behind by older boost-core runs. Scope is
     * limited by the plan-time `pruneLegacyFlatSibling` flag, NOT a path-shape
     * heuristic — an ASSET write can also end in `/SKILL.md` (e.g.
     * `examples/SKILL.md`), and pruning from it would delete the skill's own
     * just-written `examples.md` sibling asset.
     */
    private function pruneLegacyFlatSibling(string $baseDir, PendingWrite $pending): void
    {
        if (! $pending->pruneLegacyFlatSibling) {
            return;
        }

        $suffix = '/' . AgentTarget::SKILL_FILE;
        $legacyRelative = substr($pending->relativePath, 0, -strlen($suffix)) . '.md';
        @unlink($baseDir . '/' . $legacyRelative);
    }
}
