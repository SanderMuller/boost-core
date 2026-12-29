<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Conventions;

use SanderMuller\BoostCore\Config\BoostConfig;
use SanderMuller\BoostCore\Skills\Skill;
use SanderMuller\BoostCore\Skills\Subagent;
use SanderMuller\BoostCore\Sync\InstalledPackages;
use SanderMuller\BoostCore\Sync\SyncManifest;

/**
 * The conventions build for one sync transaction.
 *
 * Discovers the conventions schema ONCE and builds the collaborators the sync
 * needs: the slot {@see ConventionsInliner} (run over vendor + host skills,
 * subagents AND assembled guidance), the rendered `## Project Conventions` `section` (null when
 * no allowlisted vendor ships a schema; the drop-gate later decides whether it is
 * actually written), discovery `diagnostics`, and the {@see ConventionTokenLeakScanner}.
 *
 * This is the single conventions-build authority — `ConventionTokenLeakScanner::
 * fromConfig()` delegates here, so the build is defined once.
 *
 * **Two views of the values.** The project values (`$config->conventions`) feed
 * everything that lands in a TRACKED file: the guidance bodies, the rendered
 * section, and the block drop gate. They feed the subagent bodies too, although
 * those files are gitignored. The effective values (project plus the
 * per-developer {@see LocalConventions}, see {@see EffectiveConventions}) feed
 * only the written skill bodies, which live in gitignored directories. So a
 * local file never changes a tracked byte, and `sync --check` gives the same
 * result for tracked files with and without one.
 *
 * @internal
 */
final readonly class ConventionsPass
{
    /**
     * @param  list<Diagnostic>  $diagnostics  schema discovery + validation diagnostics, plus the per-developer layer's warnings
     */
    private function __construct(
        private ConventionsInliner $inliner,
        private SlotResolver $resolver,
        private ?string $section,
        private array $diagnostics,
        private ?ConventionsInliner $skillInliner = null,
    ) {}

    /**
     * @param  ?LocalConventions  $local  the per-developer layers; null or empty = project values only
     */
    public static function build(InstalledPackages $packages, BoostConfig $config, ?LocalConventions $local = null): self
    {
        $local ??= LocalConventions::none();

        /** @var list<Diagnostic> $diagnostics */
        $diagnostics = $local->diagnostics;

        ['sources' => $sources, 'diagnostics' => $convDiagnostics] = (new SchemaDiscovery($packages))->discover(
            $config->allowedVendors,
            conventionsDeclared: $config->conventions !== [] || ! $local->isEmpty(),
        );
        $diagnostics = [...$diagnostics, ...$convDiagnostics];

        /** @var array<string, mixed> $composed */
        $composed = [];
        $section = null;
        $effective = null;
        if ($sources !== []) {
            // The scaffold seed = max of every source's minRequired, from the FULL
            // source set so an out-of-range low-major vendor can't lower it.
            $seed = (new ConventionsBlockEmitter())->scaffoldSeed($sources);

            // Effective host schema-version = what the rendered block actually
            // carries: GuidanceComposer spreads $conventions AFTER the seed, so an
            // operator pin (`withConventions(['schema-version' => N])`) overrides
            // the seed. Enforcement must test the SAME value, or it would apply a
            // different vendor subset than the version the block advertises.
            $pinned = $config->conventions['schema-version'] ?? null;
            $hostVersion = is_int($pinned) ? $pinned : $seed;

            // Schema-version handshake (spec §3.9): drop any vendor whose declared
            // range excludes the host version — its slots never compose (tokens
            // resolve to errors) + an ERROR diagnostic gates validate --strict and
            // sync --check. Sync itself stays lenient (the diagnostic is rendered,
            // not fatal). Null/'*' ranges always pass (no false-trip).
            ['applied' => $applied, 'diagnostics' => $versionDiagnostics] = ConventionsSchema::enforceSchemaVersion($sources, $hostVersion);
            $diagnostics = [...$diagnostics, ...$versionDiagnostics];

            if ($applied !== []) {
                $schema = new ConventionsSchema($applied);
                $diagnostics = [...$diagnostics, ...$schema->validate($config->conventions)];
                $composed = $schema->compose();
                $effective = EffectiveConventions::resolve($config->conventions, $local, $schema, $composed);
                $diagnostics = [...$diagnostics, ...$effective->diagnostics];
            }

            $section = (new GuidanceComposer())->renderConventionsSection($config->conventions, $seed);
        }

        /** @var list<string> $slotRoots */
        $slotRoots = [];
        $properties = $composed['properties'] ?? null;
        if (is_array($properties)) {
            foreach (array_keys($properties) as $root) {
                if (is_string($root) && $root !== 'schema-version') {
                    $slotRoots[] = $root;
                }
            }
        }

        $resolver = new SlotResolver($config->conventions, $composed);

        $skillInliner = null;
        if ($effective instanceof EffectiveConventions && $effective->differsFromProject()) {
            $skillInliner = new ConventionsInliner(new SlotResolver($effective->values, $composed), $slotRoots);
        }

        return new self(new ConventionsInliner($resolver, $slotRoots), $resolver, $section, $diagnostics, $skillInliner);
    }

    public function inliner(): ConventionsInliner
    {
        return $this->inliner;
    }

    /**
     * The rendered `## Project Conventions` block, or null when no allowlisted
     * vendor ships a schema. The drop-gate decides whether it is actually written.
     */
    public function section(): ?string
    {
        return $this->section;
    }

    /**
     * @return list<Diagnostic>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    public function leakScanner(): ConventionTokenLeakScanner
    {
        return new ConventionTokenLeakScanner($this->inliner, $this->resolver);
    }

    /**
     * Inline conventions tokens into each skill body, plus the per-skill
     * self-check (positional warnings for a token left raw). `requiresRuntime` is
     * true if ANY skill still needs the rendered block; `errors` are render-class
     * token errors (fail --check); `inlinedAny` is positive proof of migration.
     *
     * Those signals come from the project values. The returned bodies come from
     * the effective values when a per-developer layer changed one (see
     * {@see effectiveSkillBody()}).
     *
     * @param  list<Skill>  $skills
     * @return array{skills: list<Skill>, requiresRuntime: bool, errors: list<string>, inlinedAny: bool, selfCheck: list<Diagnostic>, keepReasons: list<KeepReason>}
     */
    public function inlineSkills(array $skills): array
    {
        $out = [];
        $requiresRuntime = false;
        $inlinedAny = false;
        /** @var list<string> $errors */
        $errors = [];
        /** @var list<Diagnostic> $selfCheck */
        $selfCheck = [];
        /** @var list<KeepReason> $keepReasons */
        $keepReasons = [];

        foreach ($skills as $skill) {
            // Project-view pass: its signals feed the drop gate of the TRACKED
            // `## Project Conventions` block, so they must not depend on a
            // local file (else CLAUDE.md would differ between machines).
            $result = $this->inliner->inline($skill->body);
            if ($result->requiresRuntimeConventions) {
                $requiresRuntime = true;
            }

            if ($result->inlinedAny) {
                $inlinedAny = true;
            }

            $errors = [...$errors, ...$result->errors];
            foreach ($this->inliner->dependencyCauses($result->body) as $cause) {
                $keepReasons[] = new KeepReason('skill: ' . $skill->name, $cause);
            }

            $body = $this->effectiveSkillBody($skill, $result, $selfCheck);
            $out[] = $skill->withBody($body);
            $selfCheck = [...$selfCheck, ...$this->selfCheck('skill: ' . $skill->name, $body, $result->errors)];
        }

        return ['skills' => $out, 'requiresRuntime' => $requiresRuntime, 'errors' => $errors, 'inlinedAny' => $inlinedAny, 'selfCheck' => $selfCheck, 'keepReasons' => $keepReasons];
    }

    /**
     * Inline conventions tokens into each subagent body, from the project values.
     *
     * A subagent never decides whether the tracked `## Project Conventions`
     * block stays: its errors fail `sync --check`, and nothing else is reported
     * to the drop gate.
     *
     * @param  list<Subagent>  $subagents
     * @return array{subagents: list<Subagent>, errors: list<string>, selfCheck: list<Diagnostic>}
     */
    public function inlineSubagents(array $subagents): array
    {
        $out = [];
        /** @var list<string> $errors */
        $errors = [];
        /** @var list<Diagnostic> $selfCheck */
        $selfCheck = [];

        foreach ($subagents as $subagent) {
            $result = $this->inliner->inline($subagent->body);
            $errors = [...$errors, ...$result->errors];
            $selfCheck = [...$selfCheck, ...$this->selfCheck('subagent: ' . $subagent->name, $result->body, $result->errors)];
            $out[] = $subagent->withBody($result->body);
        }

        return ['subagents' => $out, 'errors' => $errors, 'selfCheck' => $selfCheck];
    }

    /**
     * The body to WRITE for a skill: the effective-view render when a local
     * layer changed a value, else the project-view render. When the effective
     * render has an error the project render does not have, a local value
     * caused it: the project-view body is written and a warning is added, so a
     * local file never adds a render error (which would fail `sync --check`).
     *
     * @param  list<Diagnostic>  $selfCheck
     */
    private function effectiveSkillBody(Skill $skill, InlineResult $projectResult, array &$selfCheck): string
    {
        if (! $this->skillInliner instanceof ConventionsInliner) {
            return $projectResult->body;
        }

        $effectiveResult = $this->skillInliner->inline($skill->body);
        $introduced = array_diff($effectiveResult->errors, $projectResult->errors);
        if ($introduced !== []) {
            $selfCheck[] = Diagnostic::warning(null, sprintf(
                'skill: %s — a per-developer conventions value made a token fail to render (%s); the skill is written with the project values instead',
                $skill->name,
                implode('; ', $introduced),
            ));

            return $projectResult->body;
        }

        return $effectiveResult->body;
    }

    /**
     * Inline slot tokens into each guidance body + decide the conventions-block
     * drop gate (§2). The block is KEPT when ANY live artifact still needs it: a
     * skill (`skillRequiresRuntime`), a guidance body with a legacy `$.slot` ref /
     * unresolved token, or a guidance body that still POINTS at the section
     * (heading-relative prose — §3b, conservative keep). It DROPS only on positive
     * proof of full migration (something inlined, nothing needs runtime, no token
     * errored). `errors` are guidance-local render-class token errors.
     *
     * @param  array<string, array{body: string, isClaude: bool}>  $guidanceFiles
     * @param  list<KeepReason>  $skillKeepReasons  keep-reasons already collected from skills
     * @return array{files: array<string, array{body: string, isClaude: bool}>, section: ?string, errors: list<string>, selfCheck: list<Diagnostic>, keepReasons: list<KeepReason>, blockKept: bool}
     */
    public function inlineGuidanceAndGate(string $projectRoot, array $guidanceFiles, bool $skillRequiresRuntime, bool $skillInlinedAny, SyncManifest $priorManifest, array $skillKeepReasons = []): array
    {
        $guidanceRequiresRuntime = false;
        $anyInlined = $skillInlinedAny;
        /** @var list<string> $errors */
        $errors = [];
        /** @var list<Diagnostic> $selfCheck */
        $selfCheck = [];
        /** @var list<KeepReason> $keepReasons */
        $keepReasons = $skillKeepReasons;
        foreach ($guidanceFiles as $file => $info) {
            $result = $this->inliner->inline($info['body']);
            $guidanceFiles[$file]['body'] = $result->body;
            $errors = [...$errors, ...$result->errors];
            $selfCheck = [...$selfCheck, ...$this->selfCheck($file, $result->body, $result->errors)];
            if ($result->inlinedAny) {
                $anyInlined = true;
            }

            // KEEP the block if the emitted body needs runtime resolution OR
            // depends on the section by prose pointer OR the EXISTING
            // on-disk content (which migrate() may preserve as residual) carries a
            // legacy ref / pointer. Fail toward keep. Scan only the
            // content that will SURVIVE this sync: a file boost
            // owns is regenerated (scan its surviving residual, or nothing for
            // owned-markerless); a file boost doesn't own is preserved wholesale
            // (scan it). Strips boost's own rendered block either way.
            $existing = is_file($projectRoot . '/' . $file) ? (string) @file_get_contents($projectRoot . '/' . $file) : '';
            $boostOwns = $existing !== '' && $priorManifest->ownsGuidance($file, hash('sha256', $existing));
            $existingResidual = $this->survivingGuidanceForGate($existing, $boostOwns);
            if ($result->requiresRuntimeConventions
                || $this->inliner->dependsOnConventions($result->body)
                || $this->inliner->dependsOnConventions($existingResidual)
            ) {
                $guidanceRequiresRuntime = true;
            }

            $keepReasons = [...$keepReasons, ...$this->guidanceKeepReasons($file, $result->body, $existingResidual)];
        }

        // Drop ONLY on positive proof of full migration; otherwise KEEP (a
        // pure-conventions project with no token skills renders the block as-is,
        // backward-safe; any uncertainty fails toward keep).
        $fullyMigrated = $anyInlined && ! $skillRequiresRuntime && ! $guidanceRequiresRuntime && $errors === [];
        $effectiveSection = ($this->section !== null && ! $fullyMigrated) ? $this->section : null;
        $blockKept = $effectiveSection !== null;

        // The block is kept but no specific artifact pinned it — a pure-conventions
        // project that simply hasn't adopted tokens yet (anyInlined=false, nothing
        // needs runtime). Informational, not a problem; record so the surfaces can
        // explain the kept block rather than leaving it unexplained.
        if ($blockKept && $keepReasons === []) {
            $keepReasons[] = new KeepReason('(no migration yet)', 'no conventions tokens have been inlined yet — the block renders as-is (backward-safe)');
        }

        // When the block DROPS, keep-reasons are irrelevant (fully migrated).
        if (! $blockKept) {
            $keepReasons = [];
        }

        return ['files' => $guidanceFiles, 'section' => $effectiveSection, 'errors' => $errors, 'selfCheck' => $selfCheck, 'keepReasons' => $keepReasons, 'blockKept' => $blockKept];
    }

    /**
     * Keep-reasons contributed by ONE guidance file: causes in the emitted body
     * plus causes in the surviving on-disk residual, de-duplicated by cause so a
     * ref present in both isn't reported twice for the same file.
     *
     * @return list<KeepReason>
     */
    private function guidanceKeepReasons(string $file, string $body, string $residual): array
    {
        $seen = [];
        foreach ([...$this->inliner->dependencyCauses($body), ...$this->inliner->dependencyCauses($residual)] as $cause) {
            $seen[$cause] = true;
        }

        $out = [];
        foreach (array_keys($seen) as $cause) {
            $out[] = new KeepReason('guidance: ' . $file, $cause);
        }

        return $out;
    }

    /**
     * Self-check: warning-level diagnostics for a token left RAW in a
     * freshly-rendered body, made positional with a `<label>:<line>` locator.
     * Reuses {@see ConventionsInliner::scanLeaks()} so sync-time, doctor, and
     * validate classify identically. Warnings only — the gate stays the recorded
     * token errors. On a healthy render it emits nothing: a token that is raw
     * there was escaped in the source, so it is meant to be literal.
     *
     * @param  list<string>  $errors  the render errors of this body
     * @return list<Diagnostic>
     */
    private function selfCheck(string $label, string $body, array $errors): array
    {
        if ($errors === []) {
            return [];
        }

        $out = [];
        foreach ($this->inliner->scanLeaks($body) as $hit) {
            $where = $label . ':' . $hit->line;
            $out[] = Diagnostic::warning($hit->path, $hit->kind === LeakHit::KIND_FENCE_OPENER
                ? sprintf('unprocessed `boost:conv` fence at %s', $where)
                : sprintf('conventions token%s left raw at %s', $hit->path !== null ? sprintf(' "%s"', $hit->path) : '', $where));
        }

        return $out;
    }

    /**
     * Remove boost's OWN rendered `## Project Conventions` block (heading + the
     * following ```yaml fence) from content, so the drop-gate's existing-content
     * scan doesn't treat boost's own prior render as a dependency (that would make
     * the block undroppable). Operator prose pointers and residual
     * refs/tokens elsewhere survive.
     */
    private function withoutRenderedConventionsBlock(string $content): string
    {
        return (string) preg_replace('/##\s+Project Conventions\s*\R+```yaml\R.*?\R```[ \t]*\R?/su', '', $content);
    }

    /**
     * The portion of an existing guidance file that will SURVIVE this sync — the
     * only content the drop gate should scan for a conventions dependency.
     * Keys on OWNERSHIP, not just marker presence:
     *  - boost does NOT own the file → preserved wholesale → scan all of it (minus
     *    boost's own rendered block);
     *  - boost OWNS it (regenerated wholesale): a markerless owned file's prior
     *    body does NOT survive → scan nothing; a legacy marker-bearing owned file
     *    keeps only its OUT-OF-MARKER residual → scan that.
     */
    private function survivingGuidanceForGate(string $content, bool $boostOwns): string
    {
        if (! $boostOwns) {
            return $this->withoutRenderedConventionsBlock($content);
        }

        if (! str_contains($content, '<!-- boost-core:')) {
            return '';
        }

        $residual = (string) preg_replace('/<!-- boost-core:[a-z]+:start -->.*?<!-- boost-core:[a-z]+:end -->/su', '', $content);

        return $this->withoutRenderedConventionsBlock($residual);
    }
}
