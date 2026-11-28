<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Commands;

use SanderMuller\BoostCore\Config\BoostConfigLoader;
use SanderMuller\BoostCore\Config\BoostConfigNotFoundException;
use SanderMuller\BoostCore\Config\BoostConfigPath;
use SanderMuller\BoostCore\Conventions\ConventionsAudit;
use SanderMuller\BoostCore\Conventions\ConventionsSchema;
use SanderMuller\BoostCore\Conventions\EffectiveConventions;
use SanderMuller\BoostCore\Conventions\KeepReason;
use SanderMuller\BoostCore\Conventions\LocalConventionsLoader;
use SanderMuller\BoostCore\Conventions\SchemaDiscovery;
use SanderMuller\BoostCore\Skills\Command as BoostCommand;
use SanderMuller\BoostCore\Skills\Guideline;
use SanderMuller\BoostCore\Skills\Skill;
use SanderMuller\BoostCore\Skills\Subagent;
use SanderMuller\BoostCore\Sync\InstalledPackages;
use SanderMuller\BoostCore\Sync\SkillShipmentIndex;
use SanderMuller\BoostCore\Sync\SyncEngine;
use SanderMuller\BoostCore\Sync\SyncResult;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\StrictUnifiedDiffOutputBuilder;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * `boost where` — list every skill, guideline, command, and subagent that
 * would land in agent dirs, grouped by origin (host `.ai/`, scanned vendor
 * package, remote skill source). Skills and subagents also surface
 * host-vs-vendor shadowing inline so consumers using `withAllowedVendors` +
 * host overrides can audit which copy actually ships.
 *
 * Resolution path is the same as `boost sync --check` — tag-filtered,
 * collision-resolved. Caller-injected vendors (the wrapper-package
 * pattern that `project-boost-laravel` uses for laravel/boost-bundled
 * skills) are NOT visible from this command — they are runtime-only
 * inputs to `SyncEngine::sync(injectedVendorSkills: ...)` and require
 * the wrapper package's own CLI surface to enumerate.
 *
 * @internal
 */
final class WhereCommand extends BoostBaseCommand implements TouchesResolutionPipeline
{
    public function __construct(
        // Injection seam for tests — null means "read the real Composer
        // runtime via InstalledPackages::fromComposer()" inside
        // SyncEngine::default($this->injectedPackages). Production calls go through default().
        private readonly ?InstalledPackages $injectedPackages = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('boost:where')
            ->setDescription('Show every skill, guideline, command, and subagent grouped by its origin: host `.ai/`, scanned vendor packages, remote skill sources, and host overrides.');
        $this->addWorkingDirOption();
        $this->addConfigOption();
        $this->addOption(
            'diff',
            null,
            InputOption::VALUE_REQUIRED,
            'For a single host skill OR guideline that shadows an allowlisted vendor copy, print a unified diff between the host file and the vendor file. Pass the name as the value: `--diff=deploy`. Skills are matched first, then guidelines.',
        );
        $this->addOption(
            'conventions',
            null,
            InputOption::VALUE_NONE,
            'Print the effective Project Conventions slot values with provenance (declared / schema-default / missing) — the on-request audit surface (0.15.0). Combine with --json for a machine-readable shape.',
        );
        $this->addOption(
            'json',
            null,
            InputOption::VALUE_NONE,
            'With --conventions, emit the resolved slot set as JSON.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $projectRoot = $this->resolveProjectRoot($input);
        $configOverride = $this->configFileOption($input);

        if ($input->getOption('conventions') === true) {
            return $this->executeConventions($io, $projectRoot, $input->getOption('json') === true, $configOverride);
        }

        $diffSkill = $input->getOption('diff');
        if (is_string($diffSkill) && $diffSkill !== '') {
            return $this->executeDiff($io, $projectRoot, $diffSkill, $configOverride);
        }

        // Surface which config is live (root vs .config/boost.php). Best-effort —
        // a resolution error (e.g. both present) is reported by the sync below.
        try {
            $io->writeln(sprintf('Config: <info>%s</info>', BoostConfigPath::resolve($projectRoot, $configOverride)->path));
        } catch (Throwable) {
            // surfaced below
        }

        try {
            $result = SyncEngine::default($this->injectedPackages, $configOverride)->sync($projectRoot, checkOnly: true);
            $inspection = SyncEngine::default($this->injectedPackages, $configOverride)->resolveForInspection($projectRoot);
        } catch (BoostConfigNotFoundException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $io->error('boost:where failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        // Sync may have caught + converted errors (collisions, render
        // failures, remote-source issues) into `SyncResult::errors`
        // rather than throwing — surface them so the operator sees what
        // the live sync would surface, not a falsely-clean origin map.
        if ($result->hasErrors()) {
            foreach ($result->errors as $error) {
                $io->error($error);
            }

            return self::FAILURE;
        }

        if ($inspection['skills'] === [] && $inspection['guidelines'] === [] && $inspection['commands'] === [] && $inspection['subagents'] === []) {
            $io->success('Nothing resolved. (Did you run `boost install`? Is `.ai/` populated and are vendors allowlisted in `boost.php`?)');

            return self::SUCCESS;
        }

        $remoteKeys = array_flip($inspection['remoteSourceKeys']);
        $scannedSkillKeys = array_flip($inspection['scannedSkillVendorKeys']);
        $scannedGuidelineKeys = array_flip($inspection['scannedGuidelineVendorKeys']);
        // Both maps come from the `@api` SkillShipmentIndex so this command and
        // a wrapper's own `where` derive shadowing from one implementation —
        // see that class for why the derivation, not just the rendering, is the
        // part worth sharing.
        $shipment = SkillShipmentIndex::from($result);
        $shadowedBy = $shipment->shadowedVendorMap();
        $guidelineShadowedBy = $shipment->guidelineShadowedVendorMap();

        // Per-category label inputs — keeps each section from
        // mislabeling an origin based on a sibling pipeline:
        //  - SKILLS: scanned skill vendors + remote sources.
        //  - GUIDELINES: scanned guideline vendors only (no remote-
        //    guideline pipeline exists today, so isRemote = false).
        //  - COMMANDS: Phase 1 host-only (vendor commands deferred to
        //    Phase 4 of agent-commands-sync), so both flags = false.
        //  - SUBAGENTS: host + vendor, but no remote pipeline, so isRemote =
        //    false and the scanned-key map stays empty (origins are labelled
        //    from the vendor name itself).
        $this->renderCategory($io, 'SKILLS', '.ai/skills/ (host)', $this->groupSkillsByOrigin($inspection['skills']), $remoteKeys, $scannedSkillKeys, $shadowedBy, 'skill');
        $this->renderCategory($io, 'GUIDELINES', '.ai/guidelines/ (host)', $this->groupGuidelinesByOrigin($inspection['guidelines']), [], $scannedGuidelineKeys, $guidelineShadowedBy, 'guideline');
        $this->renderCategory($io, 'COMMANDS', '.ai/commands/ (host)', $this->groupCommandsByOrigin($inspection['commands']), [], [], [], 'command');

        // renderCategory expects SkillShipmentIndex's shape: one comma-joined
        // string per name. A list renders as "Array".
        $subagentShadowVendors = [];
        foreach ($inspection['subagentShadows'] as $shadow) {
            $subagentShadowVendors[$shadow['subagent']][] = $shadow['shadowedVendor'];
        }

        $subagentShadowedBy = array_map(
            static fn (array $vendors): string => implode(', ', array_unique($vendors)),
            $subagentShadowVendors,
        );

        $this->renderCategory($io, 'SUBAGENTS', '.ai/subagents/ (host)', $this->groupSubagentsByOrigin($inspection['subagents']), [], [], $subagentShadowedBy, 'subagent');

        $shadowNotes = [];
        if ($result->hostShadows !== []) {
            $shadowNotes[] = sprintf('%d host skill(s)', count($result->hostShadows));
        }

        if ($result->hostGuidelineShadows !== []) {
            // Count UNIQUE host guidelines, not shadow events — one host
            // guideline can shadow the same name across multiple vendors
            // (don't overstate the total).
            $uniqueGuidelines = count(array_unique(array_column($result->hostGuidelineShadows, 'guideline')));
            $shadowNotes[] = sprintf('%d host guideline(s)', $uniqueGuidelines);
        }

        if ($shadowNotes !== []) {
            $io->newLine();
            $io->note(sprintf(
                '%s shadow allowlisted-vendor copies. Listed inline with `(shadows <vendor>)`.',
                implode(' + ', $shadowNotes),
            ));
        }

        $this->renderConventionsDiagnostics($io, $result);

        return self::SUCCESS;
    }

    private function renderConventionsDiagnostics(SymfonyStyle $io, SyncResult $result): void
    {
        if ($result->diagnostics === []) {
            return;
        }

        $io->section('Project Conventions');
        foreach ($result->diagnostics as $diagnostic) {
            $glyph = match ($diagnostic->level) {
                'error' => '<fg=red>✗</>',
                'warning' => '<fg=yellow>⚠</>',
                'info' => '<fg=cyan>ℹ</>',
                default => ' ',
            };
            $slot = $diagnostic->slot === null ? '' : "{$diagnostic->slot}: ";
            $vendor = $diagnostic->vendor === null ? '' : " ({$diagnostic->vendor})";
            $io->writeln("{$glyph} {$slot}{$diagnostic->message}{$vendor}");
        }
    }

    /**
     * @param  array<string, list<string>>  $byOrigin
     * @param  array<string, int>  $remoteKeys
     * @param  array<string, int>  $scannedKeys
     * @param  array<string, string>  $shadowedBy
     */
    private function renderCategory(
        SymfonyStyle $io,
        string $title,
        string $hostOrigin,
        array $byOrigin,
        array $remoteKeys,
        array $scannedKeys,
        array $shadowedBy,
        string $itemNoun,
    ): void {
        if ($byOrigin === []) {
            return;
        }

        $io->newLine();
        $io->writeln(sprintf('<fg=blue;options=bold>%s</>', $title));
        $io->writeln(str_repeat('═', mb_strlen($title)));

        ksort($byOrigin);
        foreach ($byOrigin as $origin => $names) {
            $isRemote = isset($remoteKeys[$origin]);
            $isVendor = isset($scannedKeys[$origin]);
            $io->newLine();
            $io->writeln($this->renderOrigin($origin, count($names), $isRemote, $isVendor, $hostOrigin, $itemNoun));
            sort($names);
            foreach ($names as $name) {
                $line = '  • ' . $name;
                if ($origin === $hostOrigin && isset($shadowedBy[$name])) {
                    $line .= sprintf(' <fg=gray>(shadows %s)</>', $shadowedBy[$name]);
                }

                $io->writeln($line);
            }
        }
    }

    /**
     * @param  list<Skill>  $skills
     * @return array<string, list<string>>
     */
    private function groupSkillsByOrigin(array $skills): array
    {
        $byOrigin = [];
        foreach ($skills as $skill) {
            $origin = $skill->sourceVendor ?? '.ai/skills/ (host)';
            $byOrigin[$origin] ??= [];
            $byOrigin[$origin][] = $skill->name;
        }

        return $byOrigin;
    }

    /**
     * @param  list<Guideline>  $guidelines
     * @return array<string, list<string>>
     */
    private function groupGuidelinesByOrigin(array $guidelines): array
    {
        $byOrigin = [];
        foreach ($guidelines as $guideline) {
            $origin = $guideline->sourceVendor ?? '.ai/guidelines/ (host)';
            $byOrigin[$origin] ??= [];
            $byOrigin[$origin][] = $guideline->name;
        }

        return $byOrigin;
    }

    /**
     * @param  list<BoostCommand>  $commands
     * @return array<string, list<string>>
     */
    private function groupCommandsByOrigin(array $commands): array
    {
        $byOrigin = [];
        foreach ($commands as $command) {
            $origin = $command->sourceVendor ?? '.ai/commands/ (host)';
            $byOrigin[$origin] ??= [];
            $byOrigin[$origin][] = $command->name;
        }

        return $byOrigin;
    }

    /**
     * @param  list<Subagent>  $subagents
     * @return array<string, list<string>>
     */
    private function groupSubagentsByOrigin(array $subagents): array
    {
        $byOrigin = [];
        foreach ($subagents as $subagent) {
            $origin = $subagent->sourceVendor ?? '.ai/subagents/ (host)';
            $byOrigin[$origin] ??= [];
            $byOrigin[$origin][] = $subagent->name;
        }

        return $byOrigin;
    }

    private function renderOrigin(string $origin, int $count, bool $isRemote, bool $isVendor, string $hostOrigin, string $itemNoun): string
    {
        // A `<vendor>/<package>` key can legally belong to both a
        // scanned Composer vendor AND a `withRemoteSkills(...)` entry
        // (their item names must still be unique upstream), so the
        // label must name the mixed case rather than pick one side and
        // lie. The host case beats everything.
        $tag = match (true) {
            $origin === $hostOrigin => '<fg=green>host</>',
            $isRemote && $isVendor => '<fg=magenta>vendor+remote</>',
            $isRemote => '<fg=magenta>remote</>',
            $isVendor => '<fg=cyan>vendor</>',
            default => '<fg=yellow>unknown</>',
        };

        return sprintf('%s · %s · %d %s(s)', $tag, $origin, $count, $itemNoun);
    }

    /**
     * `boost where --diff=<name>` — show a unified diff between a host
     * skill OR guideline that shadows an allowlisted vendor copy and the
     * vendor's upstream version. Answers "what exactly differs in this
     * override" so a maintainer can decide whether the host copy still
     * earns its keep vs upstream, or can be dropped + replaced with the
     * vendor version. Skills are matched first, then guidelines.
     */
    /**
     * The on-request convention audit surface. With inlining
     * the always-loaded `## Project Conventions` block is dropped once a project
     * is fully migrated, so this is how an operator inspects the effective
     * resolved slots + their provenance (declared / schema-default / missing) —
     * a human table, or `--json` for a machine-readable shape.
     */
    private function executeConventions(SymfonyStyle $io, string $projectRoot, bool $asJson, ?string $configOverride = null): int
    {
        try {
            $config = (new BoostConfigLoader())->load($projectRoot, $configOverride);
        } catch (BoostConfigNotFoundException $boostConfigNotFoundException) {
            $io->error($boostConfigNotFoundException->getMessage());

            return self::FAILURE;
        }

        $packages = $this->injectedPackages ?? InstalledPackages::fromComposer();
        $local = (new LocalConventionsLoader())->forProject($projectRoot, $configOverride, $config);
        ['sources' => $sources] = (new SchemaDiscovery($packages))->discover(
            $config->allowedVendors,
            conventionsDeclared: $config->conventions !== [] || ! $local->isEmpty(),
        );
        $schema = $sources === [] ? null : new ConventionsSchema($sources);
        $composed = $schema === null ? [] : $schema->compose();
        $effective = $schema === null ? null : EffectiveConventions::resolve($config->conventions, $local, $schema, $composed);

        // Effective values (project plus the per-developer layer). `source` is
        // null for a schema default or a missing slot.
        $rows = array_map(
            static fn (array $row): array => [
                ...$row,
                'source' => $row['provenance'] === ConventionsAudit::DECLARED ? $effective?->sourceOf($row['path']) : null,
            ],
            (new ConventionsAudit())->audit($effective === null ? $config->conventions : $effective->values, $composed),
        );

        if ($asJson) {
            // Unchanged machine contract: a top-level list of slot rows. The
            // 0.18.0 block-status / keep-reasons are a human-output addition only —
            // changing this to an object would break existing `jq '.[].path'`
            // automation against `boost where --conventions --json`.
            $io->writeln((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $block = $this->conventionsBlockStatus($projectRoot, $configOverride, hasSchema: $sources !== []);

        if ($rows === []) {
            $io->success('No Project Conventions slots are defined by allowlisted vendors.');
        } else {
            $io->section('Project Conventions (effective resolved values)');
            foreach ($local->loadedFiles() as $file) {
                $io->writeln(sprintf('Per-developer values from <info>%s</info> apply to skills only; tracked files use boost.php.', $file));
            }

            $io->table(
                ['Slot', 'Provenance', 'Source', 'Value'],
                array_map(static fn (array $row): array => [
                    $row['path'],
                    $row['provenance'],
                    $row['source'] ?? '—',
                    $row['provenance'] === ConventionsAudit::MISSING ? '—' : self::renderConventionValue($row['value']),
                ], $rows),
            );
        }

        $this->renderConventionsBlockStatus($io, $block);

        return self::SUCCESS;
    }

    /**
     * The drop-gate decision for the `## Project Conventions` block — computed via
     * a check-only sync so `where` reports the same kept/dropped state (and the
     * keep-reasons behind it) the next real sync would produce, without writing.
     *
     * Four states, never conflated:
     *  - `none`    — no allowlisted vendor declares a schema, so there is no block
     *                to keep or drop (NOT a "drop"; nothing ever rendered);
     *  - `kept`    — the gate kept the block; `keepReasons` says why. Reached even
     *                when the sync reported errors, because a `boost:conv` token
     *                error KEEPS the block — exactly the case this feature explains;
     *  - `dropped` — the gate ran and dropped the block on proof of full migration;
     *  - `unknown` — the gate did NOT run: the sync threw, aborted before guidance
     *                assembly (a skill-source collision), or a guideline render
     *                failure skipped the guidance write. Distinguished by
     *                `conventionsEvaluated` — NOT by `errors`, since benign
     *                check-only advisories (e.g. an uncached `withRemoteSkills`
     *                "would fetch") populate `errors` while the gate ran fine.
     *
     * @return array{state: string, keepReasons: list<array{artifact: string, cause: string}>}
     */
    private function conventionsBlockStatus(string $projectRoot, ?string $configOverride, bool $hasSchema): array
    {
        if (! $hasSchema) {
            return ['state' => 'none', 'keepReasons' => []];
        }

        try {
            $result = SyncEngine::default($this->injectedPackages, $configOverride)->sync($projectRoot, checkOnly: true);
        } catch (Throwable) {
            return ['state' => 'unknown', 'keepReasons' => []];
        }

        // The gate never ran (collision abort / render-fail skip) → the block
        // state is genuinely unknown; reporting "dropped" would falsely claim
        // full migration. Gate on whether it was evaluated, not on errors.
        if (! $result->conventionsEvaluated) {
            return ['state' => 'unknown', 'keepReasons' => []];
        }

        if ($result->conventionsBlockKept) {
            return [
                'state' => 'kept',
                'keepReasons' => array_map(static fn (KeepReason $r): array => $r->toArray(), $result->conventionsKeepReasons),
            ];
        }

        return ['state' => 'dropped', 'keepReasons' => []];
    }

    /**
     * @param  array{state: string, keepReasons: list<array{artifact: string, cause: string}>}  $block
     */
    private function renderConventionsBlockStatus(SymfonyStyle $io, array $block): void
    {
        switch ($block['state']) {
            case 'none':
                // No schema → no block ever rendered. The "no slots" line above
                // already conveys this; stay quiet to avoid a misleading "dropped".
                return;
            case 'unknown':
                $io->writeln('<comment>Project Conventions block: status unavailable — the check-only sync could not complete (run `boost sync --check` to see why).</comment>');

                return;
            case 'dropped':
                $io->writeln("<info>Project Conventions block: dropped (fully migrated — values inline into each agent's skills).</info>");

                return;
            default:
                $io->writeln('<comment>Project Conventions block: kept. Held open by:</comment>');
                foreach ($block['keepReasons'] as $reason) {
                    $io->writeln(sprintf('  • %s — %s', $reason['artifact'], $reason['cause']));
                }
        }
    }

    private static function renderConventionValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function executeDiff(SymfonyStyle $io, string $projectRoot, string $name, ?string $configOverride = null): int
    {
        try {
            $engine = SyncEngine::default($this->injectedPackages, $configOverride);
            $paths = $engine->resolveSkillShadowPaths($projectRoot, $name);
            $noun = 'skill';
            if ($paths === null) {
                $noun = 'guideline';
                $guidelineMatches = $engine->resolveGuidelineShadowPaths($projectRoot, $name);

                // Multiple allowlisted vendors publish this guideline name — the
                // host shadows them ALL, so --diff can't pick one upstream to
                // compare against (don't silently diff against the first +
                // ignore the rest).
                if (count($guidelineMatches) > 1) {
                    $vendors = array_map(static fn (array $m): string => $m['vendor'], $guidelineMatches);
                    $io->error(sprintf(
                        "Guideline `%s` shadows %d allowlisted vendor copies (%s); `--diff` can't pick one. Run `boost where` to see all shadowed vendors.",
                        $name,
                        count($guidelineMatches),
                        implode(', ', $vendors),
                    ));

                    return self::FAILURE;
                }

                $paths = $guidelineMatches[0] ?? null;
            }
        } catch (BoostConfigNotFoundException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $io->error('boost:where --diff failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        if ($paths === null) {
            $io->error(sprintf(
                '`%s` is not shadowing an allowlisted vendor copy. Either no host skill/guideline of that name exists in `.ai/`, or no allowlisted vendor publishes a tag-eligible skill/guideline of the same name. Run `boost where` (no flag) to see the resolved origin map.',
                $name,
            ));

            return self::FAILURE;
        }

        $hostContent = @file_get_contents($paths['hostPath']);
        $vendorContent = @file_get_contents($paths['vendorPath']);

        if ($hostContent === false || $vendorContent === false) {
            $io->error('Could not read one or both source files for diff.');

            return self::FAILURE;
        }

        // Identical content is a legitimate "no override needed" signal.
        if ($hostContent === $vendorContent) {
            $io->success(sprintf(
                'Host %s `%s` is byte-identical to the `%s` vendor copy. The override earns nothing — consider removing `%s` and shipping the vendor version.',
                $noun,
                $name,
                $paths['vendor'],
                $paths['hostPath'],
            ));

            return self::SUCCESS;
        }

        $io->writeln(sprintf('<fg=blue;options=bold>Shadow diff — `%s` (host) vs `%s` (vendor)</>', $name, $paths['vendor']));
        $io->newLine();

        $differ = new Differ(new StrictUnifiedDiffOutputBuilder([
            'fromFile' => 'vendor: ' . $paths['vendorPath'],
            'toFile' => 'host:   ' . $paths['hostPath'],
        ]));
        $io->write($differ->diff($vendorContent, $hostContent));

        return self::SUCCESS;
    }
}
